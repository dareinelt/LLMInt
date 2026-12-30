<?php

/**
 * lib/image_generation.php
 *
 * Shared helpers for the ImageInt integration.
 *
 * Pipeline: chat → tool call `generate_image` → ImageInt
 * (POST /v1/images/generations) → job polling (GET {status_url}) → PNG in
 * `image_output/` → markdown image in the chat answer. Long-running jobs can be
 * announced by e-mail: the user's consent is recorded in `image_notifications`
 * and drained by api/image_notify_worker.php (cron/CLI), which survives a
 * closed browser tab.
 *
 * The compute-heavy part – Qwen-Image-2.1 plus its prompt enhancer – lives in
 * the separate project ImageInt (https://github.com/dareinelt/ImageInt) and is
 * reached over HTTP exactly like SpeechInt (lib/speech_dictation.php) and the
 * document converter: the base URL comes from the IMAGEINT_URL environment
 * variable (docker-compose) and falls back to the active row of the
 * `image_endpoints` table, so an administrator can point LLMInt at one or
 * several ImageInt instances at runtime. PHP never shells out.
 *
 * Loading contract: while ImageInt is still loading its models it answers 503
 * with `transient: true` (plus a Retry-After header). That is *not* a failure –
 * imageIntGenerate() retries in a bounded loop and finally reports a waiting
 * message (see the `loading` key of the return values). Only a 503 with
 * `error: "host_unsupported"` is a permanent misconfiguration and is reported
 * as such.
 *
 * The PNG is copied into `image_output/` as soon as it exists. That is what
 * makes the chat message self-contained: ImageInt only keeps a job for
 * IMAGEINT_JOB_RETENTION_SECONDS (24 h by default) and its `image_url` points
 * at its own host, which a browser cannot necessarily reach.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/reverse_proxy.php';
require_once __DIR__ . '/mailer.php';

/**
 * Default ceiling of the whole image operation, in seconds. A full 2K render
 * on a CPU host takes roughly 35 minutes, so this matches ImageInt's
 * IMAGEINT_IMAGE_TIMEOUT default of 7200 s.
 */
const IMAGE_INT_TIMEOUT_DEFAULT = 7200;

/** Default ceiling of the sync window (IMAGEINT_SYNC_TIMEOUT), in seconds. */
const IMAGE_INT_SYNC_TIMEOUT_DEFAULT = 120;

/**
 * How long the chat request itself waits for the PNG before it hands the job
 * back to the browser.
 *
 * Deliberately short and independent of IMAGEINT_SYNC_TIMEOUT: ImageInt answers
 * 202 as soon as it accepted the job, so a long inline wait only delays the
 * consent question and the job block – and every second spent here is a second
 * in which the browser (and any proxy in front of PHP) may report a timeout
 * while ImageInt is in fact still rendering.
 */
const IMAGE_INT_INLINE_WAIT_DEFAULT = 25;

/** Default interval between two job polls, in seconds. */
const IMAGE_INT_POLL_INTERVAL_DEFAULT = 15;

/** Relative directory (from the application root) the PNGs are cached in. */
const IMAGE_INT_OUTPUT_DIR = 'image_output';

/**
 * All configured ImageInt endpoints, ordered like the admin card shows them.
 *
 * @return array<int,array<string,mixed>>
 */
function imageIntEndpoints(): array
{
    try {
        $rows = getDb()->query(
            'SELECT * FROM image_endpoints ORDER BY sort_order ASC, id ASC'
        )->fetchAll();
    } catch (Throwable $_e) {
        return [];
    }
    return is_array($rows) ? $rows : [];
}

/** One ImageInt endpoint by id; null when it does not exist. */
function imageIntEndpoint(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    try {
        $stmt = getDb()->prepare('SELECT * FROM image_endpoints WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
    } catch (Throwable $_e) {
        return null;
    }
    return is_array($row) ? $row : null;
}

/** Endpoint explicitly selected in the admin area (0 = "first active one"). */
function imageIntEndpointId(): int
{
    $id = (int) getSetting('image_endpoint_id', '0');
    return $id > 0 ? $id : 0;
}

/**
 * The endpoint used for the next request.
 *
 * The endpoint selected in the admin area wins; without a selection the first
 * active endpoint in sort order is used, so a fresh installation works as soon
 * as a single endpoint has been added.
 */
function imageIntActiveEndpoint(): ?array
{
    $endpoints = imageIntEndpoints();
    if ($endpoints === []) {
        return null;
    }

    $wanted = imageIntEndpointId();
    if ($wanted > 0) {
        foreach ($endpoints as $endpoint) {
            if ((int) $endpoint['id'] === $wanted && (int) $endpoint['is_active'] === 1) {
                return $endpoint;
            }
        }
    }

    foreach ($endpoints as $endpoint) {
        if ((int) $endpoint['is_active'] === 1) {
            return $endpoint;
        }
    }
    return null;
}

/**
 * Base URL of the ImageInt service.
 *
 * Environment first (docker-compose), then the active `image_endpoints` row.
 * An empty value means "not deployed".
 */
function imageIntUrl(): string
{
    $url = trim((string) (getenv('IMAGEINT_URL') ?: ''));
    if ($url === '') {
        $endpoint = imageIntActiveEndpoint();
        $url = $endpoint === null ? '' : trim((string) $endpoint['base_url']);
    }
    return rtrim($url, '/');
}

/** Optional shared secret of the ImageInt service (X-Auth-Token header). */
function imageIntToken(): string
{
    $token = trim((string) (getenv('IMAGEINT_TOKEN') ?: ''));
    if ($token === '') {
        $endpoint = imageIntActiveEndpoint();
        $token = $endpoint === null ? '' : trim((string) ($endpoint['token'] ?? ''));
    }
    return $token;
}

/**
 * Ceiling of the whole image operation including job polling, in seconds.
 *
 * ImageInt renders on a CPU, so a full 2K canvas takes roughly 35 minutes:
 * 7200 s by default. The value is deliberately *not* the timeout of a single
 * HTTP call – imageIntHttpCall() clamps its own per-request timeouts well
 * below that.
 */
function imageIntTimeout(): int
{
    $timeout = (int) (getenv('IMAGEINT_TIMEOUT') ?: 0);
    if ($timeout <= 0) {
        $endpoint = imageIntActiveEndpoint();
        $timeout = $endpoint === null ? 0 : (int) $endpoint['timeout'];
    }
    if ($timeout <= 0) {
        $timeout = IMAGE_INT_TIMEOUT_DEFAULT;
    }
    return max(30, min(7200, $timeout));
}

/**
 * Configured ceiling of the sync window (IMAGEINT_SYNC_TIMEOUT).
 *
 * This is *not* how long the chat request blocks – that is imageIntInlineWait(),
 * which is deliberately much shorter. The value only bounds the two derived
 * timeouts: the job-creating POST (imageIntCreateTimeout()) and the inline
 * polling window. Keeping it configurable lets an installation with a very
 * slow gateway stretch the create call without touching the code.
 */
function imageIntSyncTimeout(): int
{
    $timeout = (int) (getenv('IMAGEINT_SYNC_TIMEOUT') ?: 0);
    if ($timeout <= 0) {
        $timeout = IMAGE_INT_SYNC_TIMEOUT_DEFAULT;
    }
    return max(5, min(600, $timeout));
}

/**
 * Inline window of the chat request: how long `imageIntGenerate()` polls a
 * freshly created job before it returns it as `pending`.
 *
 * A quick render (GPU host, small model) still lands directly in the answer,
 * everything longer goes to the browser, which shows the job block with the
 * consent question and polls api/image_status.php. Never longer than
 * IMAGE_INT_INLINE_WAIT_DEFAULT, whatever IMAGEINT_SYNC_TIMEOUT says.
 */
function imageIntInlineWait(): int
{
    return max(0, min(IMAGE_INT_INLINE_WAIT_DEFAULT, imageIntSyncTimeout()));
}

/**
 * Timeout of the single job-creating POST.
 *
 * ImageInt only probes its model servers (≤ 10 s each) and then answers 202, so
 * this is short on purpose: a host that keeps the request open longer is busy,
 * and the chat must say so instead of blocking for two minutes.
 */
function imageIntCreateTimeout(): int
{
    return min(45, max(20, imageIntSyncTimeout()));
}

/**
 * Where the effective ImageInt URL comes from.
 *
 * The admin card needs this because environment variables (docker-compose) take
 * precedence over the endpoint table – without showing the origin an
 * administrator would edit a row that has no effect.
 *
 * @return string 'env', 'endpoint' or 'none'.
 */
function imageIntUrlSource(): string
{
    if (trim((string) (getenv('IMAGEINT_URL') ?: '')) !== '') {
        return 'env';
    }
    return imageIntActiveEndpoint() === null ? 'none' : 'endpoint';
}

/** Human-readable origin label for the admin card. */
function imageIntSourceLabel(string $source): string
{
    switch ($source) {
        case 'env':
            return 'Umgebungsvariable (docker-compose)';
        case 'endpoint':
            return 'Bild-Endpunkt in der Datenbank';
        default:
            return 'nicht konfiguriert';
    }
}

/** Display name of one `image_endpoints` row (alias, else host and port). */
function imageIntEndpointLabel(array $endpoint): string
{
    $alias = trim((string) ($endpoint['alias'] ?? ''));
    if ($alias !== '') {
        return $alias;
    }

    $url  = trim((string) ($endpoint['base_url'] ?? ''));
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return $url === '' ? 'Endpunkt #' . (int) ($endpoint['id'] ?? 0) : $url;
    }

    $port = parse_url($url, PHP_URL_PORT);
    return $host . (is_int($port) ? ':' . $port : '');
}

/**
 * Mask a stored ImageInt token for display.
 *
 * The secret itself never reaches the browser; only its length and the last
 * four characters are shown so an administrator can recognise the right token.
 */
function imageIntMaskToken(string $token): string
{
    $token = trim($token);
    if ($token === '') {
        return '– kein Token –';
    }

    $length = strlen($token);
    if ($length <= 4) {
        return str_repeat('•', $length);
    }
    return '••••••••' . substr($token, -4);
}

/** Whether the image generation is offered at all (admin switch). */
function imageIntEnabled(): bool
{
    return getSetting('image_generation_enabled', '1') === '1';
}

/**
 * Built-in image models of ImageInt, used as a fallback before the live model
 * list of the active endpoint has been loaded.
 *
 * @return array<string,string> model id => display label
 */
function imageIntKnownModels(): array
{
    return [
        'Qwen/Qwen-Image-2.1'       => 'Qwen-Image-2.1',
        'Qwen/Qwen-Image-2.1-Turbo' => 'Qwen-Image-2.1-Turbo (8 Schritte, Q4, nur CUDA)',
    ];
}

/**
 * Globally selected image model. Empty means "the default of the active
 * ImageInt endpoint". The setting applies to every user of this installation.
 */
function imageIntModel(): string
{
    return trim(getSetting('image_model', ''));
}

/** Human-readable label of an image model id. */
function imageIntModelLabel(string $model): string
{
    $model = trim($model);
    if ($model === '') {
        return 'Automatisch (Standard des ImageInt-Servers)';
    }
    $known = imageIntKnownModels();
    if (isset($known[$model])) {
        return $known[$model];
    }
    $parts = explode('/', $model);
    return (string) end($parts);
}

/**
 * Available models parsed from the ImageInt `/v1/models` body.
 *
 * The body is the shape the gateway returns:
 *   {"image":{"active":"…","available":[{"id":"…","label":"…", …}]}, …}
 * Older endpoints without the catalog fall back to the served component model.
 *
 * @param array<string,mixed> $modelsBody Decoded `/v1/models` response body.
 * @return array<int,array<string,mixed>>
 */
function imageIntAvailableModels(array $modelsBody): array
{
    $image = $modelsBody['image'] ?? null;
    if (!is_array($image)) {
        $image = [];
    }

    $result = [];
    $available = $image['available'] ?? null;
    if (is_array($available)) {
        foreach ($available as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? ''));
            $result[] = [
                'id'          => $id,
                'label'       => $label !== '' ? $label : imageIntModelLabel($id),
                'description' => trim((string) ($entry['description'] ?? '')),
                'steps'       => isset($entry['steps']) && is_numeric($entry['steps'])
                    ? (int) $entry['steps'] : null,
                'quant'       => trim((string) ($entry['quant'] ?? '')),
                'default'     => !empty($entry['default']),
                'active'      => !empty($entry['active']),
            ];
        }
    }

    if ($result === []) {
        $component = $modelsBody['models']['image'] ?? null;
        if (is_array($component)) {
            $id = trim((string) ($component['model'] ?? ''));
            if ($id !== '') {
                $result[] = [
                    'id'          => $id,
                    'label'       => imageIntModelLabel($id),
                    'description' => '',
                    'steps'       => null,
                    'quant'       => '',
                    'default'     => true,
                    'active'      => true,
                ];
            }
        }
    }

    return $result;
}

/**
 * Ask ImageInt to switch its active model (POST /v1/models/select).
 *
 * The image server unloads the current pipeline and loads the new checkpoint
 * in the background, so this returns quickly with `loading` = true while the
 * download/load runs. The selection is global – every user of LLMInt uses it.
 *
 * @return array{ok:bool,http:int,error:string,message:string,loading:bool,
 *               state:string,model:string}
 */
function imageIntSelectModel(string $model, ?string $url = null, ?string $token = null): array
{
    $base   = $url === null ? imageIntUrl() : rtrim(trim($url), '/');
    $secret = $token === null ? imageIntToken() : trim($token);

    $result = [
        'ok'      => false,
        'http'    => 0,
        'error'   => '',
        'message' => '',
        'loading' => false,
        'state'   => '',
        'model'   => $model,
    ];
    if ($base === '') {
        $result['error']   = 'not_configured';
        $result['message'] = 'Es ist kein Bild-Endpunkt konfiguriert.';
        return $result;
    }

    $response = imageIntHttpCall($base . '/v1/models/select', [
        'method'  => 'POST',
        'json'    => ['model' => $model],
        'timeout' => 60,
        'token'   => $secret,
    ]);

    $data = is_array($response['data']) ? $response['data'] : [];
    $result['http']    = $response['http'];
    $result['error']   = $response['error'];
    $result['message'] = $response['message'];
    $result['loading'] = $response['loading'];
    $result['ok']      = $response['ok'];
    $result['state']   = (string) ($data['state'] ?? '');
    $result['model']   = trim((string) ($data['model'] ?? '')) ?: $model;
    return $result;
}

/**
 * Switch ImageInt back to its configured default model.
 *
 * Used when the admin clears the global model selection ("Automatisch"). The
 * default is read from `GET /v1/models` (`image.default`).
 *
 * @return array{ok:bool,http:int,error:string,message:string,loading:bool,
 *               state:string,model:string}
 */
function imageIntResetModel(?string $url = null, ?string $token = null): array
{
    $models = imageIntModels($url, $token);
    $body   = is_array($models['models']) ? $models['models'] : [];
    $image  = is_array($body['image'] ?? null) ? $body['image'] : [];
    $default = trim((string) ($image['default'] ?? ($image['configured'] ?? '')));
    if ($default === '') {
        return [
            'ok'      => true,
            'http'    => (int) ($models['http'] ?? 0),
            'error'   => '',
            'message' => '',
            'loading' => false,
            'state'   => '',
            'model'   => '',
        ];
    }
    return imageIntSelectModel($default, $url, $token);
}

// ── Benchmark ────────────────────────────────────────────────────────────────

/**
 * Fixed defaults of the image benchmark.
 *
 * A benchmark run must be comparable across machines: same prompt, same
 * canvas, same seed, same sampling steps, enhancer off. Defaults are the
 * documented reference values; callers may override runs/size/seed/steps.
 *
 * @return array{prompt:string,size:string,seed:int,steps:int,runs:int,warmup:int,enhance:bool,model:string}
 */
function imageIntBenchmarkDefaults(): array
{
    return [
        'prompt'  => 'A red panda sitting in fresh snow, soft overcast daylight, '
            . 'detailed fur, photorealistic, 35mm photograph',
        'size'    => '1024x1024',
        'seed'    => 42,
        'steps'   => 0, // 0 = model default (40 base / 8 Turbo)
        'runs'    => 3,
        'warmup'  => 1,
        'enhance' => false,
        'model'   => '',
    ];
}

/**
 * Basic statistics (min, max, mean, median, sample standard deviation) of a
 * numeric series, used for the per-image benchmark times.
 *
 * @param array<int|float|string> $values
 * @return array{count:int,min:?float,max:?float,mean:?float,median:?float,stdev:?float}
 */
function imageIntBenchmarkStats(array $values): array
{
    $numbers = [];
    foreach ($values as $value) {
        if (is_numeric($value)) {
            $numbers[] = (float) $value;
        }
    }
    $count = count($numbers);
    if ($count === 0) {
        return ['count' => 0, 'min' => null, 'max' => null, 'mean' => null, 'median' => null, 'stdev' => null];
    }

    sort($numbers, SORT_NUMERIC);
    $mean = array_sum($numbers) / $count;
    if ($count % 2 === 1) {
        $median = $numbers[intdiv($count, 2)];
    } else {
        $median = ($numbers[intdiv($count, 2) - 1] + $numbers[intdiv($count, 2)]) / 2.0;
    }
    $variance = 0.0;
    foreach ($numbers as $number) {
        $variance += ($number - $mean) ** 2;
    }
    $stdev = $count > 1 ? sqrt($variance / ($count - 1)) : 0.0;

    return [
        'count'  => $count,
        'min'    => round($numbers[0], 1),
        'max'    => round($numbers[$count - 1], 1),
        'mean'   => round($mean, 1),
        'median' => round($median, 1),
        'stdev'  => round($stdev, 1),
    ];
}

/**
 * Run one measured image generation and return its timings.
 *
 * The job is submitted asynchronously (`wait: false`) and polled quickly
 * (500 ms) so the wall clock is not distorted by the 15 s chat poll interval.
 * `generation_ms` prefers the image server's own `timings.render_ms` (the pure
 * diffusion render) and falls back to the job's total time.
 *
 * @param array<string,mixed> $payload Request body for POST /v1/images/generations.
 * @return array<string,mixed>
 */
function imageIntBenchmarkRun(array $payload, string $base, string $token, int $deadline): array
{
    $startedAt = microtime(true);
    $response = imageIntHttpCall($base . '/v1/images/generations', [
        'method'  => 'POST',
        'json'    => $payload,
        'timeout' => min(120, max(30, imageIntSyncTimeout())),
        'token'   => $token,
    ]);

    if (!$response['ok']) {
        return [
            'ok'          => false,
            'loading'     => $response['loading'],
            'retry_after' => $response['retry_after'],
            'error'       => $response['error'] !== '' ? $response['error'] : 'http_' . $response['http'],
            'message'     => $response['message'],
        ];
    }

    $job = is_array($response['data']) ? $response['data'] : [];
    $statusUrl = (string) ($job['status_url'] ?? '');

    while (true) {
        $status = (string) ($job['status'] ?? '');
        if ($status === 'done' || $status === 'error') {
            break;
        }
        if ($statusUrl === '') {
            if (isset($job['b64_json']) || isset($job['image_url'])) {
                $job['status'] = 'done';
                break;
            }
            $job['status'] = 'error';
            $job['error'] = 'bad_response';
            $job['message'] = 'ImageInt hat für den Benchmark-Auftrag keine status_url geliefert.';
            break;
        }
        if (microtime(true) >= $deadline) {
            return [
                'ok'          => false,
                'loading'     => false,
                'retry_after' => 0,
                'error'       => 'timeout',
                'message'     => 'Der Benchmark-Auftrag hat die Zeitgrenze überschritten.',
            ];
        }

        usleep(500000);
        $poll = imageIntHttpCall($statusUrl, ['timeout' => 30, 'token' => $token]);
        if (!$poll['ok']) {
            if ($poll['loading'] || $poll['error'] === 'unreachable' || $poll['error'] === 'timeout') {
                continue;
            }
            return [
                'ok'          => false,
                'loading'     => false,
                'retry_after' => 0,
                'error'       => $poll['error'] !== '' ? $poll['error'] : 'http_' . $poll['http'],
                'message'     => $poll['message'],
            ];
        }
        $data = is_array($poll['data']) ? $poll['data'] : [];
        $job = array_merge($job, $data);
        $job['status_url'] = $statusUrl;
    }

    $wallMs = (int) round((microtime(true) - $startedAt) * 1000);
    if ((string) ($job['status'] ?? '') !== 'done') {
        return [
            'ok'          => false,
            'loading'     => false,
            'retry_after' => 0,
            'error'       => (string) ($job['error'] ?? 'image_error'),
            'message'     => (string) ($job['message'] ?? 'Die Benchmark-Generierung ist fehlgeschlagen.'),
        ];
    }

    $timings = is_array($job['timings'] ?? null) ? $job['timings'] : [];
    $renderMs = isset($timings['render_ms']) ? (int) $timings['render_ms'] : null;
    $totalMs = isset($timings['total_ms']) ? (int) $timings['total_ms'] : $wallMs;
    $generationMs = ($renderMs !== null && $renderMs > 0) ? $renderMs : $totalMs;

    return [
        'ok'                 => true,
        'job_id'             => (string) ($job['job_id'] ?? ''),
        'seed'               => isset($job['seed']) ? (int) $job['seed'] : null,
        'width'              => isset($job['width']) ? (int) $job['width'] : null,
        'height'             => isset($job['height']) ? (int) $job['height'] : null,
        'model'              => (string) ($job['model'] ?? ''),
        'render_ms'          => $renderMs,
        'total_ms'           => $totalMs,
        'wall_ms'            => $wallMs,
        'generation_ms'      => $generationMs,
        'generation_seconds' => round($generationMs / 1000, 3),
        'image_bytes'        => isset($job['image_bytes']) ? (int) $job['image_bytes'] : null,
    ];
}

/**
 * Reproducible image-generation benchmark against the active ImageInt endpoint.
 *
 * The benchmark uses a fixed prompt, canvas, seed and step count, disables the
 * prompt enhancer by default and discards warm-up runs. It reports the
 * generation time per image (from the job timings) plus min/max/mean/median/
 * standard deviation and records the hardware/model metadata so results from
 * different machines can be compared.
 *
 * @param array<string,mixed> $options prompt,size,seed,steps,runs,warmup,enhance,model
 * @return array<string,mixed>
 */
function imageIntBenchmark(array $options = []): array
{
    $defaults = imageIntBenchmarkDefaults();
    $base = imageIntUrl();
    if ($base === '') {
        return [
            'ok'      => false,
            'error'   => 'not_configured',
            'message' => 'Es ist kein Bild-Endpunkt konfiguriert.',
        ];
    }
    $token = imageIntToken();

    $prompt = trim((string) ($options['prompt'] ?? ''));
    if ($prompt === '') {
        $prompt = $defaults['prompt'];
    }
    $size = trim((string) ($options['size'] ?? ''));
    if ($size === '') {
        $size = $defaults['size'];
    }
    $seed = max(0, min(2147483647, isset($options['seed']) ? (int) $options['seed'] : $defaults['seed']));
    $steps = max(0, min(200, isset($options['steps']) ? (int) $options['steps'] : 0));
    $runs = max(1, min(10, isset($options['runs']) ? (int) $options['runs'] : $defaults['runs']));
    $warmup = max(0, min(3, isset($options['warmup']) ? (int) $options['warmup'] : $defaults['warmup']));
    $enhance = !empty($options['enhance']);
    $model = trim((string) ($options['model'] ?? ''));
    if ($model === '') {
        $model = imageIntModel();
    }

    $ready = imageIntReady($base, $token, ['timeout' => 20]);
    if (!$ready['ok']) {
        return [
            'ok'          => false,
            'loading'     => $ready['loading'],
            'busy'        => $ready['busy'],
            'retry_after' => $ready['retry_after'],
            'error'       => $ready['error'] !== '' ? $ready['error'] : ($ready['loading'] ? 'service_loading' : 'not_ready'),
            'message'     => $ready['message'],
        ];
    }

    $configResponse = imageIntHttpCall($base . '/v1/config', ['timeout' => 15, 'token' => $token]);
    $configData = is_array($configResponse['data']) ? $configResponse['data'] : [];
    $hostInfo = is_array($configData['host'] ?? null) ? $configData['host'] : [];
    $healthResponse = imageIntHttpCall($base . '/v1/health?fresh=1', ['timeout' => 15, 'token' => $token]);
    $healthData = is_array($healthResponse['data']) ? $healthResponse['data'] : [];
    $rawImage = is_array($healthData['components']['image'] ?? null)
        ? $healthData['components']['image'] : [];
    $parsedImage = imageIntParseComponents($healthData)['image'] ?? [];

    $loadedModel = trim((string) ($rawImage['model'] ?? $parsedImage['model'] ?? ''));
    if ($loadedModel === '') {
        $loadedModel = trim((string) ($configData['image']['active_model'] ?? ($configData['image']['model'] ?? '')));
    }

    if ($model !== '' && $loadedModel !== '' && $model !== $loadedModel) {
        $selection = imageIntSelectModel($model, $base, $token);
        if (!$selection['ok'] && !$selection['loading']) {
            return [
                'ok'      => false,
                'error'   => $selection['error'] !== '' ? $selection['error'] : 'model_switch_failed',
                'message' => $selection['message'],
            ];
        }
        return [
            'ok'          => false,
            'loading'     => true,
            'retry_after' => 15,
            'error'       => 'service_loading',
            'message'     => 'Das Bildmodell ' . imageIntModelLabel($model)
                . ' wird geladen – bitte den Benchmark danach erneut starten.',
        ];
    }

    $effectiveModel = $loadedModel !== '' ? $loadedModel : $model;
    if ($steps === 0) {
        $modelsList = $configData['image']['models'] ?? [];
        if (is_array($modelsList)) {
            foreach ($modelsList as $entry) {
                if (is_array($entry) && (string) ($entry['id'] ?? '') === $effectiveModel) {
                    if (isset($entry['steps']) && (int) $entry['steps'] > 0) {
                        $steps = (int) $entry['steps'];
                    }
                    break;
                }
            }
        }
        if ($steps === 0 && isset($configData['image']['steps'])) {
            $steps = max(0, (int) $configData['image']['steps']);
        }
    }

    $payload = [
        'prompt'        => $prompt,
        'size'          => $size,
        'seed'          => $seed,
        'enhance'       => $enhance,
        'wait'          => false,
        'include_image' => false,
    ];
    if ($model !== '') {
        $payload['model'] = $model;
    }
    if ($steps > 0) {
        $payload['steps'] = $steps;
    }

    $startedAt = microtime(true);
    $warmupRun = null;
    for ($index = 0; $index < $warmup; $index++) {
        $result = imageIntBenchmarkRun($payload, $base, $token, time() + imageIntTimeout());
        if (!$result['ok']) {
            return [
                'ok'          => false,
                'loading'     => !empty($result['loading']),
                'retry_after' => (int) ($result['retry_after'] ?? 0),
                'error'       => (string) ($result['error'] ?? 'benchmark_error'),
                'message'     => (string) ($result['message'] ?? 'Der Aufwärmlauf ist fehlgeschlagen.'),
            ];
        }
        $warmupRun = $result;
    }

    $measured = [];
    for ($run = 1; $run <= $runs; $run++) {
        $result = imageIntBenchmarkRun($payload, $base, $token, time() + imageIntTimeout());
        if (!$result['ok']) {
            return [
                'ok'          => false,
                'loading'     => !empty($result['loading']),
                'retry_after' => (int) ($result['retry_after'] ?? 0),
                'error'       => (string) ($result['error'] ?? 'benchmark_error'),
                'message'     => (string) ($result['message'] ?? 'Die Benchmark-Generierung ist fehlgeschlagen.'),
                'runs'        => $measured,
            ];
        }
        $result['run'] = $run;
        $measured[] = $result;
    }

    $generationMs = array_map(static fn(array $r): int => (int) $r['generation_ms'], $measured);
    $generationSec = array_map(static fn(array $r): float => (float) $r['generation_seconds'], $measured);
    $totalMs = array_map(static fn(array $r): int => (int) $r['total_ms'], $measured);
    $wallMs = array_map(static fn(array $r): int => (int) $r['wall_ms'], $measured);

    $hardwareHost = [];
    foreach (['cores', 'cpu_model', 'memory_gb', 'avx2', 'avx512', 'architecture', 'virtualization'] as $key) {
        if (array_key_exists($key, $hostInfo)) {
            $hardwareHost[$key] = $hostInfo[$key];
        }
    }
    $hardwareImage = [
        'model'       => $effectiveModel,
        'state'       => (string) ($rawImage['state'] ?? $parsedImage['state'] ?? ''),
        'quant'       => (string) ($rawImage['quant'] ?? $configData['image']['quant'] ?? ''),
        'device'      => (string) ($rawImage['device'] ?? ''),
        'dtype'       => (string) ($rawImage['dtype'] ?? ''),
        'engine'      => (string) ($rawImage['engine'] ?? ''),
        'cuda_gpu'    => !empty($rawImage['cuda_gpu']),
        'cpu_offload' => !empty($rawImage['cpu_offload']),
    ];
    foreach (['gpu_name', 'gpu_memory_gb'] as $key) {
        if (isset($rawImage[$key]) && $rawImage[$key] !== '') {
            $hardwareImage[$key] = $rawImage[$key];
        }
    }

    $finishedAt = microtime(true);
    return [
        'ok'        => true,
        'benchmark' => [
            'version'          => '1',
            'started_at'       => gmdate('Y-m-d\TH:i:s\Z', (int) $startedAt),
            'finished_at'      => gmdate('Y-m-d\TH:i:s\Z', (int) $finishedAt),
            'duration_seconds' => round($finishedAt - $startedAt, 2),
            'endpoint'         => $base,
            'parameters'       => [
                'prompt'  => $prompt,
                'size'    => $size,
                'seed'    => $seed,
                'steps'   => $steps,
                'enhance' => $enhance,
                'runs'    => $runs,
                'warmup'  => $warmup,
                'model'   => $effectiveModel,
            ],
            'hardware'         => [
                'host'  => $hardwareHost,
                'image' => $hardwareImage,
            ],
            'runs'             => $measured,
            'warmup_run'       => $warmupRun,
            'summary'          => [
                'count'              => count($measured),
                'generation_ms'      => imageIntBenchmarkStats($generationMs),
                'generation_seconds' => imageIntBenchmarkStats($generationSec),
                'total_ms'           => imageIntBenchmarkStats($totalMs),
                'wall_ms'            => imageIntBenchmarkStats($wallMs),
            ],
        ],
    ];
}

/**
 * Human-readable one-block summary of an imageIntBenchmark() result, used by
 * the CLI endpoint and logs.
 */
function imageIntBenchmarkSummaryText(array $result): string
{
    if (empty($result['ok'])) {
        $message = trim((string) ($result['message'] ?? ''));
        return 'Benchmark fehlgeschlagen: ' . ($message !== '' ? $message : 'Unbekannter Fehler');
    }
    $benchmark = is_array($result['benchmark'] ?? null) ? $result['benchmark'] : [];
    $params = is_array($benchmark['parameters'] ?? null) ? $benchmark['parameters'] : [];
    $hardware = is_array($benchmark['hardware'] ?? null) ? $benchmark['hardware'] : [];
    $host = is_array($hardware['host'] ?? null) ? $hardware['host'] : [];
    $image = is_array($hardware['image'] ?? null) ? $hardware['image'] : [];

    $lines = [];
    $lines[] = 'ImageInt-Benchmark ' . ($benchmark['version'] ?? '1');
    $lines[] = 'Endpunkt: ' . ($benchmark['endpoint'] ?? '');
    $lines[] = 'Modell: ' . ($params['model'] ?? '')
        . ' · Quant: ' . ($image['quant'] ?? '?')
        . ' · Gerät: ' . ($image['device'] ?? '?')
        . ' · dtype: ' . ($image['dtype'] ?? '?')
        . ' · CUDA-GPU: ' . (!empty($image['cuda_gpu']) ? 'ja' : 'nein')
        . ' · CPU-Offload: ' . (!empty($image['cpu_offload']) ? 'an' : 'aus');
    if (!empty($image['gpu_name'])) {
        $lines[] = 'GPU: ' . $image['gpu_name']
            . (isset($image['gpu_memory_gb']) ? ' (' . $image['gpu_memory_gb'] . ' GB)' : '');
    }
    $lines[] = 'Host: ' . ($host['cpu_model'] ?? '?') . ' · ' . ($host['cores'] ?? '?') . ' Kerne · '
        . ($host['memory_gb'] ?? '?') . ' GB RAM · AVX2: ' . (!empty($host['avx2']) ? 'ja' : 'nein')
        . ' · AVX-512: ' . (!empty($host['avx512']) ? 'ja' : 'nein');
    $lines[] = 'Parameter: ' . ($params['size'] ?? '?')
        . ' · Seed ' . ($params['seed'] ?? '?')
        . ' · ' . ($params['steps'] ?? '?') . ' Schritte'
        . ' · Enhancer: ' . (!empty($params['enhance']) ? 'an' : 'aus')
        . ' · Durchläufe: ' . ($params['runs'] ?? '?')
        . ' (+' . ($params['warmup'] ?? 0) . ' Aufwärmlauf verworfen)';
    $lines[] = '';

    foreach (($benchmark['runs'] ?? []) as $run) {
        if (!is_array($run)) {
            continue;
        }
        $lines[] = sprintf(
            'Durchlauf %d: %.3f s/Bild (Render %s ms, gesamt %s ms, Wand %s ms, Bild %s Bytes)',
            (int) ($run['run'] ?? 0),
            (float) ($run['generation_seconds'] ?? 0),
            isset($run['render_ms']) && $run['render_ms'] !== null ? (string) (int) $run['render_ms'] : '–',
            (string) ($run['total_ms'] ?? '–'),
            (string) ($run['wall_ms'] ?? '–'),
            (string) ($run['image_bytes'] ?? '–')
        );
    }

    $summary = is_array($benchmark['summary'] ?? null) ? $benchmark['summary'] : [];
    $seconds = is_array($summary['generation_seconds'] ?? null) ? $summary['generation_seconds'] : [];
    $millis = is_array($summary['generation_ms'] ?? null) ? $summary['generation_ms'] : [];
    $lines[] = '';
    $lines[] = sprintf(
        'Ergebnis (%d Durchläufe): Median %.3f s/Bild · Mittel %.3f s · Min %.3f s · Max %.3f s · Stdabw %.3f s',
        (int) ($summary['count'] ?? 0),
        (float) ($seconds['median'] ?? 0),
        (float) ($seconds['mean'] ?? 0),
        (float) ($seconds['min'] ?? 0),
        (float) ($seconds['max'] ?? 0),
        (float) ($seconds['stdev'] ?? 0)
    );
    $lines[] = sprintf(
        'Millisekunden: Median %.1f ms · Mittel %.1f ms · Min %.1f ms · Max %.1f ms',
        (float) ($millis['median'] ?? 0),
        (float) ($millis['mean'] ?? 0),
        (float) ($millis['min'] ?? 0),
        (float) ($millis['max'] ?? 0)
    );
    return implode("\n", $lines);
}

/**
 * Whether the chat should offer the `generate_image` tool.
 *
 * Deliberately configuration-only (no network call) so the chat page renders
 * without waiting for the image service – the same contract as
 * speechDictationConfigured().
 */
function imageIntConfigured(): bool
{
    return imageIntEnabled() && imageIntUrl() !== '';
}

/** Name of the installation, used for the {sitename} placeholder. */
function imageIntSiteName(): string
{
    $name = trim(getSetting('smtp_from_name', ''));
    return $name !== '' ? $name : 'LLMInt';
}

/**
 * Public base URL used for links inside notification mails.
 *
 * A CLI worker has no $_SERVER, so appPublicBaseUrl() would produce
 * "http://localhost". The APP_BASE_URL environment variable wins, then the
 * `image_notify_base_url` setting, then the request-derived value.
 */
function imageIntPublicBaseUrl(): string
{
    $base = trim((string) (getenv('APP_BASE_URL') ?: ''));
    if ($base === '') {
        $base = trim(getSetting('image_notify_base_url', ''));
    }
    if ($base === '') {
        $base = appPublicBaseUrl();
    }
    return rtrim($base, '/');
}

/** Deep link into the chat that carries session and job. */
function imageIntChatUrl(string $sessionId, string $jobId): string
{
    $url = imageIntPublicBaseUrl() . '/index.php';
    $params = [];
    if ($sessionId !== '') {
        $params['session'] = $sessionId;
    }
    if ($jobId !== '') {
        $params['job'] = $jobId;
    }
    if ($params === []) {
        return $url;
    }
    return $url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/** Absolute URL of a locally cached PNG (relative path below the app root). */
function imageIntAbsoluteImageUrl(string $relativePath): string
{
    $relativePath = ltrim(trim($relativePath), '/');
    if ($relativePath === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $relativePath) === 1) {
        return $relativePath;
    }
    return imageIntPublicBaseUrl() . '/' . $relativePath;
}

// ── ImageInt HTTP client ──────────────────────────────────────────────────────

/**
 * Run one HTTP request against an ImageInt endpoint.
 *
 * Every JSON call goes through here so transport details – auth header,
 * timeout, Retry-After parsing and the loading contract – exist exactly once.
 * Binary payloads (the PNG) use imageIntDownloadImage() instead.
 *
 * @param array{method?:string,json?:array<string,mixed>,timeout?:int,
 *              connect_timeout?:int,token?:string} $options
 *
 * @return array{ok:bool,http:int,error:string,message:string,loading:bool,
 *               transient:bool,timed_out:bool,retry_after:int,latency_ms:int,
 *               data:?array<string,mixed>}
 */
function imageIntHttpCall(string $url, array $options = []): array
{
    $method  = strtoupper((string) ($options['method'] ?? 'GET'));
    $timeout = max(5, min(1800, (int) ($options['timeout'] ?? 60)));
    $connect = max(1, min(60, (int) ($options['connect_timeout'] ?? 10)));
    $token   = (string) ($options['token'] ?? '');

    $result = [
        'ok'          => false,
        'http'        => 0,
        'error'       => '',
        'message'     => '',
        'loading'     => false,
        'transient'   => false,
        'timed_out'   => false,
        'retry_after' => 0,
        'latency_ms'  => 0,
        'data'        => null,
    ];

    $headers = ['Accept: application/json'];
    if ($token !== '') {
        $headers[] = 'X-Auth-Token: ' . $token;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => $connect,
        // The Retry-After header of a `transient` answer drives the retry loop,
        // so response headers are needed as well.
        CURLOPT_HEADER         => true,
    ]);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(
            $options['json'] ?? [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $startedAt = microtime(true);
    $raw       = curl_exec($ch);
    $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerLen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $curlErr   = curl_error($ch);

    $result['http']       = $httpCode;
    $result['latency_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

    if ($curlErr !== '') {
        // A timeout *after* the TCP handshake is not an unreachable host: the
        // machine answered, it just did not get around to answering the
        // request. On a CPU-only ImageInt host that is exactly what a running
        // render looks like – the render blocks the model server, the gateway's
        // readiness probe waits on it, and `/v1/ready` stays silent until the
        // client timeout expires. Keeping "busy" apart from "gone" is what lets
        // the dashboard report an Einschränkung instead of a Störung.
        $connectTime = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME);
        if (curl_errno($ch) === CURLE_OPERATION_TIMEDOUT && $connectTime > 0) {
            $result['error']     = 'timeout';
            $result['timed_out'] = true;
            $result['message']   = 'ImageInt hat innerhalb von ' . $timeout
                . ' s nicht geantwortet (Zeitüberschreitung).';
            return $result;
        }
        $result['error'] = 'unreachable';
        $result['message'] = 'ImageInt nicht erreichbar: ' . $curlErr;
        return $result;
    }

    $headerText = is_string($raw) ? substr($raw, 0, $headerLen) : '';
    $bodyText   = is_string($raw) ? substr($raw, $headerLen) : '';

    $data = json_decode($bodyText, true);
    if (is_array($data)) {
        $result['data'] = $data;
    }

    $retryAfter = 0;
    if (preg_match('/^Retry-After:\s*(\d+)/mi', $headerText, $match) === 1) {
        $retryAfter = (int) $match[1];
    } elseif (is_array($data) && isset($data['retry_after'])) {
        $retryAfter = (int) $data['retry_after'];
    }
    $result['retry_after'] = max(0, min(300, $retryAfter));

    $code      = is_array($data) ? (string) ($data['error'] ?? '') : '';
    $message   = is_array($data) ? trim((string) ($data['message'] ?? '')) : '';
    $status    = is_array($data) ? (string) ($data['status'] ?? '') : '';
    $transient = is_array($data) && !empty($data['transient']);

    if ($httpCode >= 200 && $httpCode < 300) {
        $result['ok']      = true;
        $result['message'] = $message;
        return $result;
    }

    // Still loading its models: not an error but a "try again in a moment"
    // signal. ImageInt marks those answers with `transient: true`; the
    // service_loading code is accepted as well so an older service version
    // behaves the same.
    if ($transient || $code === 'service_loading' || $status === 'loading' || $status === 'starting') {
        $result['transient']   = true;
        $result['loading']     = true;
        $result['message']     = $message !== '' ? $message : 'Das Bildmodell wird noch geladen.';
        $result['retry_after'] = $result['retry_after'] > 0 ? $result['retry_after'] : 15;
        return $result;
    }

    $result['error']   = $code !== '' ? $code : 'http_' . $httpCode;
    $result['message'] = $message !== '' ? $message : ('ImageInt meldet HTTP ' . $httpCode . '.');
    return $result;
}

/**
 * Download a binary resource (the PNG) from ImageInt.
 *
 * @return array{ok:bool,http:int,error:string,message:string,body:string,
 *               content_type:string,latency_ms:int}
 */
function imageIntDownloadImage(string $url, string $token = '', int $timeout = 60): array
{
    $result = [
        'ok'           => false,
        'http'         => 0,
        'error'        => '',
        'message'      => '',
        'body'         => '',
        'content_type' => '',
        'latency_ms'   => 0,
    ];

    $headers = [];
    if ($token !== '') {
        $headers[] = 'X-Auth-Token: ' . $token;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => max(5, min(600, $timeout)),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => $headers,
    ]);

    $startedAt = microtime(true);
    $body      = curl_exec($ch);
    $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $mime      = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $curlErr   = curl_error($ch);

    $result['http']         = $httpCode;
    $result['content_type'] = $mime;
    $result['latency_ms']   = (int) round((microtime(true) - $startedAt) * 1000);

    if ($curlErr !== '') {
        $result['error']   = 'unreachable';
        $result['message'] = 'Das Bild konnte nicht abgerufen werden: ' . $curlErr;
        return $result;
    }

    if ($httpCode === 404) {
        $result['error']   = 'not_found';
        $result['message'] = 'Der Bildauftrag ist nicht mehr abrufbar (abgelaufen).';
        return $result;
    }

    if ($httpCode < 200 || $httpCode >= 300 || !is_string($body) || $body === '') {
        $result['error']   = 'http_' . $httpCode;
        $result['message'] = 'Das Bild konnte nicht abgerufen werden (HTTP ' . $httpCode . ').';
        return $result;
    }

    $result['ok']   = true;
    $result['body'] = $body;
    return $result;
}

// ── Readiness / health ────────────────────────────────────────────────────────

/** German label of an ImageInt component key. */
function imageIntComponentLabel(string $key, array $component = []): string
{
    $label = trim((string) ($component['label'] ?? ''));
    if ($label !== '') {
        return $label;
    }
    switch ($key) {
        case 'enhancer':
            return 'Prompt-Enhancer';
        case 'image':
        case 'renderer':
            return 'Bildmodell';
        default:
            return $key !== '' ? $key : 'Komponente';
    }
}

/** German label of an ImageInt component state (`ready`, `loading`, …). */
function imageIntStateLabel(string $state, string $fallback = ''): string
{
    switch (strtolower(trim($state))) {
        case 'ready':
            return 'bereit';
        case 'loading':
            return 'lädt';
        case 'starting':
            return 'startet';
        case 'idle':
            return 'untätig';
        case 'error':
            return 'Fehler';
        case 'unreachable':
            return 'nicht erreichbar';
        case 'unconfigured':
            return 'nicht konfiguriert';
        default:
            return $fallback !== '' ? $fallback : ($state !== '' ? $state : 'unbekannt');
    }
}

/** Numeric value of a scalar, tolerating "42,5 %" and thousands separators. */
function imageIntNumeric($value): ?float
{
    if (is_int($value) || is_float($value)) {
        $number = (float) $value;
        return is_finite($number) ? $number : null;
    }
    if (!is_string($value)) {
        return null;
    }
    $clean = str_replace(['%', ' ', "\u{00A0}", "\u{202F}"], '', trim($value));
    $clean = str_replace(',', '.', $clean);
    return is_numeric($clean) ? (float) $clean : null;
}

/**
 * Normalise the optional download progress of one component.
 *
 * ImageInt reports the download of a cold start in `components[*].progress`;
 * an endpoint that does not (or an older ImageInt) leaves `known` false and the
 * admin area shows an indeterminate bar. The parser accepts a nested
 * `progress`/`download` block as well as flat fields, so either shape works.
 *
 * @return array{known:bool,percent:?float,bytes_downloaded:?int,bytes_total:?int,
 *               bytes_inconsistent:bool,files_downloaded:?int,files_total:?int,
 *               current_file:string,eta_seconds:?int,rate_bytes_per_second:?float}
 */
function imageIntComponentProgress(array $component): array
{
    $sources = [];
    foreach (['progress', 'download', 'download_progress'] as $key) {
        if (isset($component[$key]) && is_array($component[$key])) {
            $sources[] = $component[$key];
        }
    }
    $sources[] = $component;

    $pick = static function (array $names) use ($sources): ?float {
        foreach ($sources as $source) {
            foreach ($names as $name) {
                if (!array_key_exists($name, $source)) {
                    continue;
                }
                $number = imageIntNumeric($source[$name]);
                if ($number !== null) {
                    return $number;
                }
            }
        }
        return null;
    };

    $percent         = $pick(['percent', 'progress_percent', 'percentage', 'download_percent']);
    $bytesDownloaded = $pick(['bytes_downloaded', 'downloaded_bytes', 'download_bytes', 'completed_bytes']);
    $bytesTotal      = $pick(['bytes_total', 'total_bytes', 'download_total', 'size_bytes']);
    $filesDownloaded = $pick(['files_downloaded', 'downloaded_files', 'files_done', 'files_completed']);
    $filesTotal      = $pick(['files_total', 'total_files', 'file_count']);

    $filesPercent = null;
    if ($filesDownloaded !== null && $filesTotal !== null && $filesTotal > 0) {
        $filesDownloaded = min($filesDownloaded, $filesTotal);
        $filesPercent = $filesDownloaded / $filesTotal * 100;
    }

    // ImageInt counts every blob in the HuggingFace cache, while bytes_total is
    // the size of the repository. Stale blobs from an earlier revision (or an
    // interrupted download) can push the byte count above the total, which
    // would render as "23.686 MB von 17.967 MB". In that case the byte ratio is
    // unusable; the file count still tells how far the load has come.
    $bytesInconsistent = $bytesDownloaded !== null && $bytesTotal !== null
        && $bytesTotal > 0 && $bytesDownloaded > $bytesTotal;

    if ($bytesInconsistent) {
        // Ignore any percent derived from the byte ratio (ImageInt clamps its
        // own to 100) and fall back to the file count; without one the bar
        // stays indeterminate instead of pretending to be complete.
        $percent = $filesPercent;
    } else {
        if ($percent === null && $bytesDownloaded !== null && $bytesTotal !== null && $bytesTotal > 0) {
            $percent = $bytesDownloaded / $bytesTotal * 100;
        }
        if ($percent === null && $filesPercent !== null) {
            $percent = $filesPercent;
        }
    }

    $state = strtolower(trim((string) ($component['state'] ?? '')));
    if ($percent === null && ((bool) ($component['ready'] ?? false) || $state === 'ready')) {
        $percent = 100.0;
    }
    if ($percent !== null) {
        $percent = max(0.0, min(100.0, $percent));
    }

    $currentFile = '';
    foreach ($sources as $source) {
        foreach (['current_file', 'filename', 'file'] as $name) {
            if (isset($source[$name]) && is_string($source[$name]) && trim($source[$name]) !== '') {
                $currentFile = trim($source[$name]);
                break 2;
            }
        }
    }

    $eta = $pick(['eta_seconds', 'remaining_seconds']);
    $rate = $pick([
        'bytes_per_second',
        'rate_bytes_per_second',
        'speed_bytes_per_second',
    ]);
    if ($rate !== null) {
        $rate = max(0.0, round($rate, 1));
    }

    return [
        'known'                 => $percent !== null,
        'percent'               => $percent,
        'bytes_downloaded'      => $bytesDownloaded === null ? null : (int) round($bytesDownloaded),
        'bytes_total'           => $bytesTotal === null ? null : (int) round($bytesTotal),
        'bytes_inconsistent'    => $bytesInconsistent,
        'files_downloaded'      => $filesDownloaded === null ? null : (int) round($filesDownloaded),
        'files_total'           => $filesTotal === null ? null : (int) round($filesTotal),
        'current_file'          => $currentFile,
        'eta_seconds'           => $eta === null ? null : (int) round($eta),
        'rate_bytes_per_second' => $rate,
    ];
}

/**
 * Normalise the component map of an ImageInt `/v1/health` (or `/v1/ready`)
 * response into the shape the admin area consumes.
 *
 * @return array<string,array<string,mixed>>
 */
function imageIntParseComponents(array $data): array
{
    $sources = [];
    foreach (['components', 'enhancer', 'renderer', 'models', 'downloads'] as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            $sources[$key] = $data[$key];
        }
    }

    $components = [];
    foreach ($sources as $groupKey => $group) {
        // `/v1/health` may inline a single component as `"enhancer": {…}`
        // instead of `"components": {"enhancer": {…}}`.
        if (isset($group['state']) || isset($group['ready']) || isset($group['component'])) {
            $group = [(string) ($group['component'] ?? $groupKey) => $group];
        }
        foreach ($group as $name => $component) {
            if (!is_array($component)) {
                continue;
            }
            $key = is_int($name) ? (string) ($component['component'] ?? $name) : (string) $name;
            if (isset($components[$key])) {
                continue;
            }
            $state = strtolower(trim((string) ($component['state'] ?? '')));

            $components[$key] = [
                'component'     => $key,
                'label'         => imageIntComponentLabel($key, $component),
                'state'         => $state,
                'state_label'   => imageIntStateLabel($state, (string) ($component['state_label'] ?? '')),
                'ok'            => (bool) ($component['ready'] ?? $component['ok'] ?? false),
                'transient'     => (bool) ($component['transient']
                    ?? in_array($state, ['loading', 'starting'], true)),
                'model'         => (string) ($component['model'] ?? ''),
                'message'       => (string) ($component['message'] ?? ''),
                'since_seconds' => imageIntNumeric($component['since_seconds'] ?? null),
                'load_seconds'  => imageIntNumeric($component['load_seconds'] ?? null),
                'loaded_at'     => (string) ($component['loaded_at'] ?? ''),
                'progress'      => imageIntComponentProgress($component),
            ];
        }
    }

    return $components;
}

/**
 * Reachability and readiness of an ImageInt service (GET /v1/ready).
 *
 * `GET /v1/ready` answers 200 when every component is ready and 503 with
 * `Retry-After` while the models are still loading. Both cases are reported
 * separately: `ready` for the first, `loading` for the second. Only
 * `host_unsupported` is a permanent misconfiguration.
 *
 * A probe that runs into its own timeout although the connection was accepted
 * is reported as `busy`: the host is up and reachable, it just did not answer
 * in time – the normal picture while another render occupies the model server.
 * Callers must not turn that into "nicht erreichbar".
 *
 * @param array{timeout?:int,connect_timeout?:int,fresh?:bool} $options
 *
 * @return array{ok:bool,reachable:bool,loading:bool,ready:bool,busy:bool,status:string,
 *               message:string,retry_after:int,http:int,latency_ms:int,
 *               error:string,url:string,host:array<string,mixed>,
 *               components:array<string,array<string,mixed>>}
 */
function imageIntReady(?string $url = null, ?string $token = null, array $options = []): array
{
    $base   = $url === null ? imageIntUrl() : rtrim(trim($url), '/');
    $secret = $token === null ? imageIntToken() : trim($token);

    $health = [
        'ok'          => false,
        'reachable'   => false,
        'loading'     => false,
        'ready'       => false,
        'busy'        => false,
        'status'      => '',
        'message'     => '',
        'retry_after' => 0,
        'http'        => 0,
        'latency_ms'  => 0,
        'error'       => '',
        'url'         => $base,
        'host'        => [],
        'components'  => [],
    ];

    if ($base === '') {
        $health['error']   = 'not_configured';
        $health['message'] = 'Es ist kein Bild-Endpunkt konfiguriert.';
        return $health;
    }

    $timeout = max(5, min(600, (int) ($options['timeout'] ?? 15)));
    $response = imageIntHttpCall($base . '/v1/ready' . (empty($options['fresh']) ? '' : '?fresh=1'), [
        'timeout'         => $timeout,
        'connect_timeout' => max(1, min(60, (int) ($options['connect_timeout'] ?? 10))),
        'token'           => $secret,
    ]);

    $data = is_array($response['data']) ? $response['data'] : [];

    $health['components']  = imageIntParseComponents($data);
    $health['busy']        = $response['timed_out'];
    // A host that accepted the connection is reachable even when its answer
    // took too long; only a failed connection attempt means "not there".
    $health['reachable']   = $response['http'] > 0 || $response['timed_out'];
    $health['loading']     = $response['loading'];
    $health['status']      = (string) ($data['status'] ?? '');
    $health['http']        = $response['http'];
    $health['latency_ms']  = $response['latency_ms'];
    $health['retry_after'] = $response['retry_after'];
    $health['error']       = $response['error'];

    // `host_unsupported` is not a transient state: the service refuses to run
    // on this machine, and no amount of waiting will change that.
    if ($response['error'] === 'host_unsupported') {
        $health['message'] = $response['message'] !== ''
            ? $response['message']
            : 'ImageInt lehnt diesen Host ab (host_unsupported).';
        return $health;
    }

    if ($health['busy']) {
        $health['message'] = 'ImageInt ist erreichbar, antwortet aber nicht innerhalb von '
            . $timeout . ' s – der Host rechnet vermutlich noch.';
        return $health;
    }

    if ($response['ok']) {
        $health['ready'] = true;
        $health['ok']    = true;
    }

    $message = trim((string) ($data['message'] ?? ''));
    if ($message === '') {
        $message = $response['message'];
    }
    if ($message === '') {
        $message = $health['ready']
            ? 'ImageInt ist bereit.'
            : ($health['loading']
                ? 'Das Bildmodell wird noch geladen.'
                : ($health['reachable'] ? 'ImageInt ist noch nicht bereit.' : 'ImageInt nicht erreichbar.'));
    }
    $health['message'] = $message;

    return $health;
}

/**
 * Per-component detail of an ImageInt service (GET /v1/health), including the
 * `host` sizing block the admin card shows.
 *
 * @param array{timeout?:int,connect_timeout?:int,fresh?:bool} $options
 *
 * @return array{ok:bool,http:int,error:string,message:string,loading:bool,
 *               latency_ms:int,ready:bool,models:array<string,array<string,mixed>>,
 *               limits:array<string,mixed>,quant:string,
 *               host:array<string,mixed>,raw:array<string,mixed>}
 */
function imageIntHealth(?string $url = null, ?string $token = null, array $options = []): array
{
    $base   = $url === null ? imageIntUrl() : rtrim(trim($url), '/');
    $secret = $token === null ? imageIntToken() : trim($token);

    $result = [
        'ok'         => false,
        'http'       => 0,
        'error'      => '',
        'message'    => '',
        'loading'    => false,
        'latency_ms' => 0,
        'ready'      => false,
        'models'     => [],
        'limits'     => [],
        'quant'      => '',
        'host'       => [],
        'raw'        => [],
    ];

    if ($base === '') {
        $result['error']   = 'not_configured';
        $result['message'] = 'Es ist kein Bild-Endpunkt konfiguriert.';
        return $result;
    }

    $response = imageIntHttpCall($base . '/v1/health' . (empty($options['fresh']) ? '' : '?fresh=1'), [
        'timeout'         => max(5, min(600, (int) ($options['timeout'] ?? 15))),
        'connect_timeout' => max(1, min(60, (int) ($options['connect_timeout'] ?? 10))),
        'token'           => $secret,
    ]);

    $data = is_array($response['data']) ? $response['data'] : [];

    $result['http']       = $response['http'];
    $result['error']      = $response['error'];
    $result['message']    = $response['message'];
    $result['loading']    = $response['loading'];
    $result['latency_ms'] = $response['latency_ms'];
    $result['ok']         = $response['ok'];
    $result['ready']      = $response['ok'] && (bool) ($data['ready'] ?? true);
    $result['raw']        = $data;

    // Both model servers are reported individually under `components`
    // (keys `enhancer` and `image`). Older/newer shapes are tolerated.
    $result['models'] = imageIntParseComponents($data);

    $limits = $data['limits'] ?? [];
    $result['limits'] = is_array($limits) ? $limits : [];
    $result['quant']  = (string) ($data['quant'] ?? '');

    $host = $data['host'] ?? [];
    $result['host'] = is_array($host) ? $host : [];

    if (!$response['ok'] && $result['message'] === '') {
        $result['message'] = 'Der Zustand von ImageInt konnte nicht gelesen werden.';
    }

    return $result;
}

/**
 * State of both model servers (GET /v1/models). Answers 200 even while the
 * models are still loading, which makes it the second half of the admin
 * "Verbindung testen" probe.
 *
 * @return array{ok:bool,http:int,error:string,message:string,loading:bool,
 *               latency_ms:int,models:array<string,mixed>}
 */
function imageIntModels(?string $url = null, ?string $token = null): array
{
    $base   = $url === null ? imageIntUrl() : rtrim(trim($url), '/');
    $secret = $token === null ? imageIntToken() : trim($token);

    $result = [
        'ok'         => false,
        'http'       => 0,
        'error'      => '',
        'message'    => '',
        'loading'    => false,
        'latency_ms' => 0,
        'models'     => [],
    ];

    if ($base === '') {
        $result['error']   = 'not_configured';
        $result['message'] = 'Es ist kein Bild-Endpunkt konfiguriert.';
        return $result;
    }

    $response = imageIntHttpCall($base . '/v1/models', [
        'timeout' => 15,
        'token'   => $secret,
    ]);

    $result['http']       = $response['http'];
    $result['error']      = $response['error'];
    $result['message']    = $response['message'];
    $result['loading']    = $response['loading'];
    $result['latency_ms'] = $response['latency_ms'];
    $result['ok']         = $response['ok'];
    $result['models']     = is_array($response['data']) ? $response['data'] : [];

    return $result;
}

/**
 * Readiness of the active ImageInt endpoint for the admin dashboard graphic.
 *
 * The dashboard polls every 15 s, so the live probe is cached for 20 s in the
 * settings table – the same pattern speechDictationDashboardStatus() uses.
 *
 * @return array{configured:bool,url:string,source:string,ready:bool,loading:bool,
 *               busy:bool,reachable:bool,status:string,message:string,
 *               retry_after:int,checked_at:int,probed:bool}
 */
function imageIntDashboardStatus(bool $allowProbe = true): array
{
    $url = imageIntUrl();

    $status = [
        'configured'  => $url !== '',
        'url'         => $url,
        'source'      => imageIntUrlSource(),
        'ready'       => false,
        'loading'     => false,
        'busy'        => false,
        'reachable'   => false,
        'status'      => '',
        'message'     => '',
        'retry_after' => 0,
        'checked_at'  => time(),
        'probed'      => false,
    ];

    if ($url === '') {
        $status['message'] = 'Kein Bild-Endpunkt konfiguriert.';
        return $status;
    }

    $cacheKey = 'image_generation_status_cache';
    $cached   = json_decode((string) getSetting($cacheKey, ''), true);
    if (is_array($cached) && ($cached['url'] ?? '') === $url
        && (time() - (int) ($cached['checked_at'] ?? 0)) < 20) {
        return $cached + $status;
    }

    if (!$allowProbe) {
        $status['message']   = 'Noch nicht geprüft.';
        $status['reachable'] = is_array($cached) && ($cached['url'] ?? '') === $url
            ? (bool) ($cached['reachable'] ?? false)
            : false;
        return $status;
    }

    // The dashboard probe deliberately stays short: `load_stats.php` must not
    // hang for ten seconds because the render host is busy. A probe that runs
    // into that timeout is reported as `busy`, which the topology shows as an
    // Einschränkung – the 20 s cache keeps the next poll cheap either way.
    $health = imageIntReady($url, null, ['timeout' => 4, 'connect_timeout' => 2]);
    $status = [
        'configured'  => true,
        'url'         => $url,
        'source'      => imageIntUrlSource(),
        'ready'       => $health['ready'],
        'loading'     => $health['loading'],
        'busy'        => $health['busy'],
        'reachable'   => $health['reachable'],
        'status'      => $health['status'],
        'message'     => $health['message'],
        'retry_after' => $health['retry_after'],
        'checked_at'  => time(),
        'probed'      => true,
    ];

    try {
        setSetting($cacheKey, json_encode($status, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $_e) {
        // A missing cache is harmless – the next poll simply probes again.
    }

    return $status;
}

// ── Job helpers ───────────────────────────────────────────────────────────────

/** Progress message for an ImageInt job stage. */
function imageIntStageMessage(string $stage): string
{
    switch ($stage) {
        case 'enhancing':
            return 'Der Bildwunsch wird ausgearbeitet …';
        case 'rendering':
            return 'Das Bild wird gezeichnet …';
        case 'done':
            return 'Das Bild ist fertig.';
        case 'error':
            return 'Die Bildgenerierung ist fehlgeschlagen.';
        case 'queued':
        default:
            return 'Der Auftrag steht in der Warteschlange …';
    }
}

/** German label of an ImageInt job stage. */
function imageIntStageLabel(string $stage): string
{
    switch ($stage) {
        case 'enhancing':
            return 'Prompt wird ausgearbeitet';
        case 'rendering':
            return 'Bild wird gezeichnet';
        case 'done':
            return 'fertig';
        case 'error':
            return 'Fehler';
        case 'queued':
        default:
            return 'in der Warteschlange';
    }
}

/**
 * Render a duration in milliseconds as "2:41 Minuten" for the {duration}
 * placeholder and the status line.
 */
function imageIntFormatDuration(int $milliseconds): string
{
    if ($milliseconds <= 0) {
        return 'unbekannt';
    }
    $totalSeconds = (int) round($milliseconds / 1000);
    $minutes      = intdiv($totalSeconds, 60);
    $seconds      = $totalSeconds % 60;
    if ($minutes <= 0) {
        return $seconds . ' Sekunden';
    }
    return $minutes . ':' . str_pad((string) $seconds, 2, '0', STR_PAD_LEFT) . ' Minuten';
}

/**
 * Total duration of a job document in milliseconds.
 *
 * ImageInt reports `timings.enhance` / `timings.render` in seconds in its
 * documented 200/202 body and `timings.*_ms` in the job document; both shapes
 * are accepted so a change on the service side cannot silently produce a
 * "0 Sekunden" status line.
 *
 * @param array<string,mixed> $job
 */
function imageIntJobDurationMs(array $job): int
{
    $timings = is_array($job['timings'] ?? null) ? $job['timings'] : [];

    $total = 0;
    foreach (['total_ms', 'total'] as $key) {
        if (isset($timings[$key]) && is_numeric($timings[$key])) {
            $total = (int) round((float) $timings[$key]);
            break;
        }
    }
    if ($total > 0) {
        return $total;
    }

    foreach (['enhance_ms', 'render_ms', 'enhance', 'render'] as $key) {
        if (!isset($timings[$key]) || !is_numeric($timings[$key])) {
            continue;
        }
        $value = (float) $timings[$key];
        // Keys without the _ms suffix are seconds.
        $total += (int) round(str_ends_with($key, '_ms') ? $value : $value * 1000);
    }

    if ($total > 0) {
        return $total;
    }

    // Last resort: the wall clock between start and finish.
    if (isset($job['created_at'], $job['finished_at'])
        && is_numeric($job['created_at']) && is_numeric($job['finished_at'])) {
        return max(0, (int) round(((float) $job['finished_at'] - (float) $job['created_at']) * 1000));
    }

    return 0;
}

/**
 * Reduce a full job document to what the browser may see.
 *
 * The ImageInt URLs point at the service host (e.g. http://imageint:8080),
 * which a browser usually cannot reach, and they are an internal detail.
 * api/image_status.php resolves them server-side from the stored job record,
 * so the client only needs the job id.
 *
 * @param array<string,mixed> $job
 * @return array<string,mixed>
 */
function imageIntClientJob(array $job): array
{
    $client = [
        'job_id'             => (string) ($job['job_id'] ?? ''),
        'status'             => (string) ($job['status'] ?? ''),
        'stage'              => (string) ($job['stage'] ?? ''),
        'stage_label'        => imageIntStageLabel((string) ($job['stage'] ?? '')),
        'poll_after_seconds' => (int) ($job['poll_after_seconds'] ?? IMAGE_INT_POLL_INTERVAL_DEFAULT),
        'message'            => (string) ($job['message'] ?? ''),
        'prompt'             => (string) ($job['prompt'] ?? ''),
        'session_id'         => (string) ($job['session_id'] ?? ''),
    ];
    // Only the locally cached PNG is passed through. While a job is still
    // running `image_url` is the ImageInt URL (service host, token-protected),
    // which a browser cannot reach – the client learns the local path from
    // api/image_status.php once the job is done.
    $imageUrl = (string) ($job['image_url'] ?? '');
    if ($imageUrl !== '' && !preg_match('~^[a-z][a-z0-9+.-]*://~i', $imageUrl)) {
        $client['image_url'] = $imageUrl;
    }
    if (isset($job['width'])) {
        $client['width'] = (int) $job['width'];
    }
    if (isset($job['height'])) {
        $client['height'] = (int) $job['height'];
    }
    if (isset($job['duration_ms'])) {
        $client['duration_ms'] = (int) $job['duration_ms'];
    }
    // The consent payload is stored on the job record so the question survives
    // a page reload: the chat rebuilds the block from the persisted message,
    // not from api/image_status.php.
    if (isset($job['notify']) && is_array($job['notify'])) {
        $client['notify'] = $job['notify'];
    }
    return $client;
}

/** Display name of a user – the users table has no separate display column. */
function imageIntUserName(int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        $stmt = getDb()->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return trim((string) ($stmt->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Render the consent question with the placeholders that are already known
 * when the job is handed to the browser. Placeholders that only exist once the
 * render has finished ({chat_url}, {image_url}, {duration}, {width},
 * {height}) are removed instead of being shown as literal braces.
 *
 * @param array<string,string> $vars
 */
function imageIntRenderConsentText(array $vars): string
{
    $text = renderImageNotificationTemplate(getImageNotifyConsentText(), $vars);
    foreach (array_keys(imageGenerationPlaceholderHelp()) as $key) {
        $text = str_replace('{' . $key . '}', '', $text);
    }
    $text = preg_replace('/[ \t]{2,}/', ' ', $text);
    return trim((string) $text);
}

/**
 * Status of the notification row for a job, or '' when the user was never
 * asked / never asked for one.
 */
function imageIntNotificationStatus(string $jobId, int $userId): string
{
    if ($jobId === '' || $userId <= 0) {
        return '';
    }
    try {
        $stmt = getDb()->prepare(
            'SELECT status FROM image_notifications WHERE job_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$jobId, $userId]);
        return (string) ($stmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Everything the chat frontend needs to render the consent question and the
 * "notification requested" confirmation.
 *
 * `reason` explains a missing offer so the chat can say *why* no mail is
 * possible instead of silently dropping the question: `no_email` (no address in
 * the profile) or `disabled` (an administrator switched the feature off).
 *
 * @return array{enabled:bool,reason:string,email:string,consent_text:string,requested:bool}
 */
function imageIntNotifyClientPayload(int $userId, string $prompt = '', bool $requested = false): array
{
    $email = '';
    if ($userId > 0) {
        try {
            $stmt = getDb()->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $email = trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $email = '';
        }
    }

    $enabled = imageNotifyEnabled() && $email !== '';

    return [
        // Without an address in the user profile there is nothing to ask for.
        'enabled'      => $enabled,
        'reason'       => $enabled ? '' : ($email === '' ? 'no_email' : 'disabled'),
        'email'        => $email,
        'consent_text' => imageIntRenderConsentText([
            'sitename' => imageIntSiteName(),
            'username' => imageIntUserName($userId),
            'email'    => $email,
            'prompt'   => $prompt,
        ]),
        'requested'    => $requested,
    ];
}

// ── Local PNG cache ───────────────────────────────────────────────────────────
/** Absolute path of the directory the generated PNGs are cached in. */
function imageIntOutputDir(): string
{
    return dirname(__DIR__) . '/' . IMAGE_INT_OUTPUT_DIR;
}

/** File name of the cached PNG for one job id. */
function imageIntJobFileName(string $jobId): string
{
    return 'imageint-' . $jobId . '.png';
}

/**
 * Store a PNG in the local cache and return its path relative to the
 * application root (the value used in the markdown image).
 *
 * @return string Empty string when the payload is not a usable PNG.
 */
function imageIntStoreImage(string $jobId, string $binary): string
{
    if ($jobId === '' || $binary === '' || preg_match('/^[a-f0-9]{4,64}$/i', $jobId) !== 1) {
        return '';
    }

    $dir = imageIntOutputDir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return '';
    }

    $target = $dir . '/' . imageIntJobFileName($jobId);
    if (@file_put_contents($target, $binary) === false) {
        return '';
    }
    @chmod($target, 0644);

    return IMAGE_INT_OUTPUT_DIR . '/' . imageIntJobFileName($jobId);
}

/**
 * Make sure the PNG of a job is cached locally and return its relative path.
 *
 * Returns an empty string when the image cannot be obtained (expired job,
 * unreachable service, non-PNG payload) – the caller then reports
 * `image_url_error` instead of linking a broken image.
 */
function imageIntEnsureImage(array $job): string
{
    $jobId = (string) ($job['job_id'] ?? '');
    if ($jobId === '' || preg_match('/^[a-f0-9]{4,64}$/i', $jobId) !== 1) {
        return '';
    }

    $relative = IMAGE_INT_OUTPUT_DIR . '/' . imageIntJobFileName($jobId);
    if (is_file(imageIntOutputDir() . '/' . imageIntJobFileName($jobId))) {
        return $relative;
    }

    // A 200 answer carries the PNG inline; only fall back to a download when it
    // is missing.
    $b64 = (string) ($job['b64_json'] ?? '');
    if ($b64 !== '') {
        $decoded = base64_decode($b64, true);
        if (is_string($decoded) && $decoded !== '') {
            $stored = imageIntStoreImage($jobId, $decoded);
            if ($stored !== '') {
                return $stored;
            }
        }
    }

    $url = (string) ($job['image_url'] ?? '');
    if ($url === '') {
        $base = imageIntUrl();
        $url  = $base === '' ? '' : $base . '/v1/images/' . rawurlencode($jobId);
    }
    if ($url === '') {
        return '';
    }

    $download = imageIntDownloadImage($url, imageIntToken());
    if (!$download['ok']) {
        return '';
    }
    return imageIntStoreImage($jobId, $download['body']);
}

// ── Generation ────────────────────────────────────────────────────────────────

/**
 * Poll a job document until it reaches a terminal state or the deadline passes.
 *
 * @param array<string,mixed> $job The 202 body (carries status_url).
 *
 * @return array{job:array<string,mixed>,timeout:bool,polls:int}
 */
function imageIntPollJob(array $job, int $deadline, string $token, ?callable $onProgress = null): array
{
    $statusUrl = (string) ($job['status_url'] ?? '');
    $interval  = (int) ($job['poll_after_seconds'] ?? 0);
    $interval  = $interval > 0 ? min(60, $interval) : IMAGE_INT_POLL_INTERVAL_DEFAULT;
    $polls     = 0;

    if ($statusUrl === '') {
        return ['job' => $job, 'timeout' => false, 'polls' => 0];
    }

    while (time() < $deadline) {
        $status = (string) ($job['status'] ?? '');
        if ($status === 'done' || $status === 'error') {
            return ['job' => $job, 'timeout' => false, 'polls' => $polls];
        }

        // Never sleep past the deadline.
        $sleep = min($interval, max(0, $deadline - time()));
        if ($sleep <= 0) {
            break;
        }
        sleep($sleep);

        $response = imageIntHttpCall($statusUrl, ['timeout' => 30, 'token' => $token]);
        $polls++;

        if (!$response['ok']) {
            if ($response['loading']) {
                // The service is still loading; the job stays queued.
                continue;
            }
            if ($response['error'] === 'not_found') {
                $job['status']  = 'error';
                $job['stage']   = 'error';
                $job['error']   = 'not_found';
                $job['message'] = $response['message'] !== ''
                    ? $response['message']
                    : 'Der Bildauftrag ist nicht mehr abrufbar (abgelaufen).';
                return ['job' => $job, 'timeout' => false, 'polls' => $polls];
            }
            if ($response['error'] === 'unreachable' || $response['error'] === 'timeout'
                || $response['error'] === 'image_unavailable' || $response['http'] === 503) {
                // A single dropped connection – or a status answer that ran
                // into its timeout because the render keeps the model server
                // busy – must not kill a running render. The same holds for a
                // 503: while a render occupies the model server, ImageInt's
                // readiness probe fails and every other call is refused.
                continue;
            }
            $job['status']  = 'error';
            $job['stage']   = 'error';
            $job['error']   = $response['error'];
            $job['message'] = $response['message'];
            return ['job' => $job, 'timeout' => false, 'polls' => $polls];
        }

        $data = is_array($response['data']) ? $response['data'] : [];
        // The status document is the same shape as the 200 answer; keep the
        // values we already know in case the service omits them.
        $job = array_merge($job, $data);
        $job['status_url'] = $statusUrl;

        $stage = (string) ($job['stage'] ?? '');
        if ($onProgress !== null) {
            $onProgress($stage, $polls);
        }
    }

    return ['job' => $job, 'timeout' => true, 'polls' => $polls];
}

/**
 * Poll interval for a job that is still running.
 *
 * The browser starts with the short interval ImageInt suggests and backs off
 * while the job ages: a render that takes many minutes does not need a status
 * call every 15 s, and every call competes with the render for the service.
 */
function imageIntPollBackoff(array $record): int
{
    $base = max(5, IMAGE_INT_POLL_INTERVAL_DEFAULT);
    $requested = $record['requested_at'] ?? null;
    if (!is_numeric($requested)) {
        return $base;
    }
    $age = max(0, time() - (int) $requested);
    if ($age < 60) {
        return $base;
    }
    if ($age < 180) {
        return max($base, 30);
    }
    if ($age < 600) {
        return max($base, 60);
    }
    return max($base, 120);
}

/**
 * Start an image job on ImageInt and wait for it inside a bounded window.
 *
 * @param array<string,mixed> $args      Tool arguments (prompt, negative_prompt, size).
 * @param int                 $userId    Logged-in user (0 for anonymous).
 * @param string              $sessionId Chat session the job belongs to.
 *
 * @return array<string,mixed> Either a finished image (`status` = `done`,
 *                             `image_url`, `width`, `height`, `duration_ms`) or
 *                             a pending job (`pending` = true plus the keys of
 *                             imageIntClientJob()) or an error (`error`,
 *                             `message`). `loading` = true marks a waiting
 *                             state that is not an error.
 */
function imageIntGenerate(array $args, int $userId = 0, string $sessionId = ''): array
{
    $prompt = trim((string) ($args['prompt'] ?? ''));
    if ($prompt === '') {
        return [
            'error'   => 'bad_request',
            'message' => 'Es wurde keine Bildbeschreibung übergeben.',
        ];
    }

    $base = imageIntUrl();
    if ($base === '') {
        return [
            'error'   => 'not_configured',
            'message' => 'Die Bildgenerierung ist nicht konfiguriert (kein Bild-Endpunkt hinterlegt).',
        ];
    }

    $token    = imageIntToken();
    $deadline = time() + imageIntTimeout();

    writeLog('info', 'Bildgenerierung angefordert (' . mb_strlen($prompt) . ' Zeichen Prompt).');

    // 1. Readiness pre-check. A `transient` 503 means "still loading", which is
    //    retried a few times before the user is told to try again later.
    $ready = imageIntReady($base, $token, ['timeout' => 20]);
    $attempts = 1;
    while (!$ready['ok'] && $ready['loading'] && $attempts < 4) {
        $wait = min(60, max(5, (int) $ready['retry_after']));
        if (time() + $wait >= $deadline) {
            break;
        }
        writeLog('info', 'ImageInt lädt noch – erneuter Versuch in ' . $wait . ' s.');
        sleep($wait);
        $ready = imageIntReady($base, $token, ['timeout' => 20]);
        $attempts++;
    }

    if (!$ready['ok']) {
        if ($ready['loading']) {
            // Not an error: the model is still being loaded. The caller shows a
            // waiting message and the request can simply be repeated.
            return [
                'status'      => 'loading',
                'loading'     => true,
                'retry_after' => max(15, (int) $ready['retry_after']),
                'message'     => 'Das Bildmodell lädt noch, einen Moment bitte. '
                    . 'Bitte versuche es in ein paar Minuten erneut.',
            ];
        }
        if ($ready['busy']) {
            // The host took the connection but the readiness probe ran into its
            // timeout – typically because another render occupies the model
            // server. Not a failure, just "not now".
            return [
                'status'      => 'loading',
                'loading'     => true,
                'busy'        => true,
                'retry_after' => max(30, (int) $ready['retry_after']),
                'message'     => 'ImageInt rechnet gerade an einem anderen Bild. '
                    . 'Bitte versuche es in ein paar Minuten erneut.',
            ];
        }
        return [
            'error'   => $ready['error'] !== '' ? $ready['error'] : 'unreachable',
            'message' => $ready['message'],
        ];
    }

    // The globally selected model is sent with every job. If the endpoint is
    // still serving another checkpoint, start the switch and report a waiting
    // state instead of letting the first render run into the loading window.
    $selectedModel = imageIntModel();
    if ($selectedModel !== '') {
        $loadedModel = trim((string) ($ready['components']['image']['model'] ?? ''));
        if ($loadedModel !== '' && $loadedModel !== $selectedModel) {
            $selection = imageIntSelectModel($selectedModel, $base, $token);
            if (!$selection['ok'] && !$selection['loading']) {
                return [
                    'error'   => $selection['error'] !== '' ? $selection['error'] : 'image_error',
                    'message' => $selection['message'] !== ''
                        ? $selection['message']
                        : 'Das Bildmodell konnte nicht umgeschaltet werden.',
                ];
            }
            return [
                'status'      => 'loading',
                'loading'     => true,
                'retry_after' => 15,
                'message'     => 'Das Bildmodell ' . imageIntModelLabel($selectedModel)
                    . ' wird geladen, einen Moment bitte.',
            ];
        }
    }

    // 2. Create the job. `wait: false` makes ImageInt answer 202 immediately
    //    instead of holding the PHP request open for the whole render.
    $payload = ['prompt' => $prompt, 'wait' => false];
    if ($selectedModel !== '') {
        $payload['model'] = $selectedModel;
    }
    $negative = trim((string) ($args['negative_prompt'] ?? ''));
    if ($negative !== '') {
        $payload['negative_prompt'] = $negative;
    }
    $size = trim((string) ($args['size'] ?? ''));
    if ($size !== '') {
        $payload['size'] = $size;
    }

    $startedAt = microtime(true);
    $response  = imageIntHttpCall($base . '/v1/images/generations', [
        'method'  => 'POST',
        'json'    => $payload,
        'timeout' => imageIntCreateTimeout(),
        'token'   => $token,
    ]);

    if (!$response['ok']) {
        if ($response['loading']) {
            writeLog('info', 'ImageInt lädt noch: ' . $response['message']);
            return [
                'status'      => 'loading',
                'loading'     => true,
                'retry_after' => max(15, (int) $response['retry_after']),
                'message'     => $response['message'] !== ''
                    ? $response['message']
                    : 'Das Bildmodell lädt noch, einen Moment bitte.',
            ];
        }
        if ($response['timed_out']) {
            // The host took the connection but did not accept the job in time.
            // That is a busy host, not a broken one: reporting a timeout here
            // would claim a failure while ImageInt is in fact still rendering.
            writeLog('info', 'ImageInt nahm die Bildanfrage an, antwortete aber nicht innerhalb von '
                . imageIntCreateTimeout() . ' s – Dienst vermutlich beschäftigt.');
            return [
                'status'      => 'loading',
                'loading'     => true,
                'busy'        => true,
                'retry_after' => 60,
                'message'     => 'ImageInt rechnet gerade und hat die Bildanfrage noch nicht '
                    . 'angenommen. Bitte versuche es in ein paar Minuten erneut.',
            ];
        }
        if ($response['error'] === 'image_unavailable' || $response['http'] === 503) {
            // ImageInt prüft die Bereitschaft des Modells, bevor es den Auftrag
            // annimmt. Während einer laufenden Generierung ist das Modell
            // belegt und die Prüfung schlägt fehl – der Dienst ist dann
            // beschäftigt, nicht kaputt.
            writeLog('info', 'ImageInt nimmt derzeit keinen Bildauftrag an (503): ' . $response['message']);
            return [
                'status'      => 'loading',
                'loading'     => true,
                'busy'        => true,
                'retry_after' => max(30, (int) $response['retry_after']),
                'message'     => 'ImageInt rechnet gerade an einem anderen Bild und hat die '
                    . 'Anfrage deshalb nicht angenommen. Bitte versuche es in ein paar Minuten erneut.',
            ];
        }
        writeLog('warning', 'Bildgenerierung fehlgeschlagen: '
            . ($response['error'] !== '' ? $response['error'] : 'http_' . $response['http'])
            . ' – ' . $response['message']);
        return [
            'error'   => $response['error'] !== '' ? $response['error'] : 'http_' . $response['http'],
            'message' => $response['message'],
        ];
    }

    $job = is_array($response['data']) ? $response['data'] : [];
    $job['prompt'] = $prompt;
    // Kept on the stored record so api/image_status.php can back the polling
    // interval off while the render ages.
    $job['requested_at'] = time();
    if ($sessionId !== '') {
        $job['session_id'] = $sessionId;
    }

    // 3. Poll while the job is queued or running – but only inside the short
    //    inline window. Everything longer goes to the browser, which keeps the
    //    job (and the consent question) alive across a page reload.
    $syncDeadline = min($deadline, time() + imageIntInlineWait());
    $lastStage = '';
    $polled = imageIntPollJob($job, $syncDeadline, $token, static function (string $stage) use (&$lastStage): void {
        if ($stage !== '' && $stage !== $lastStage) {
            $lastStage = $stage;
            writeLog('info', 'Bildauftrag: ' . imageIntStageMessage($stage));
        }
    });
    $job = $polled['job'];

    $status = (string) ($job['status'] ?? '');
    $job['duration_ms'] = imageIntJobDurationMs($job);

    if ($status === 'done') {
        $relative = imageIntEnsureImage($job);
        if ($relative === '') {
            return [
                'error'   => 'image_unavailable',
                'message' => 'Das Bild wurde erzeugt, konnte aber nicht abgerufen werden.',
                'job_id'  => (string) ($job['job_id'] ?? ''),
            ];
        }
        $job['image_url'] = $relative;
        $job['pending']   = false;
        unset($job['b64_json']);
        writeLog('info', 'Bildgenerierung abgeschlossen in '
            . imageIntFormatDuration((int) $job['duration_ms'])
            . ' (' . (int) round(microtime(true) - $startedAt) . ' ms PHP-Zeit).');
        return $job;
    }

    if ($status === 'error') {
        return [
            'error'   => (string) ($job['error'] ?? 'image_error'),
            'message' => (string) ($job['message'] ?? 'Die Bildgenerierung ist fehlgeschlagen.'),
            'job_id'  => (string) ($job['job_id'] ?? ''),
        ];
    }

    // 4. Still running: hand the job back. The browser polls
    //    api/image_status.php, and the notification worker delivers the mail.
    unset($job['b64_json']);
    $job['pending'] = true;
    // A job whose status polls all ran into their timeout keeps the status of
    // the create answer, which may be empty. Without a status the browser
    // cannot tell "still running" from "broken", so it gets a definite one.
    if ((string) ($job['status'] ?? '') === '') {
        $job['status'] = 'running';
    }
    if ((string) ($job['stage'] ?? '') === '') {
        $job['stage'] = 'queued';
    }
    if (($job['message'] ?? '') === '') {
        $job['message'] = imageIntStageMessage((string) ($job['stage'] ?? 'queued'));
    }
    writeLog('info', 'Bildauftrag ' . (string) ($job['job_id'] ?? '?')
        . ' läuft weiter (Stage: ' . (string) ($job['stage'] ?? '') . ') und wird im Browser nachgeladen.');
    return $job;
}

/**
 * Read one job document from ImageInt (GET {status_url}).
 *
 * @return array{ok:bool,error:string,message:string,http:int,job:array<string,mixed>,expired:bool}
 */
function imageIntFetchJob(string $statusUrl, string $token = ''): array
{
    $result = [
        'ok'      => false,
        'error'   => '',
        'message' => '',
        'http'    => 0,
        'job'     => [],
        'expired' => false,
    ];

    $statusUrl = trim($statusUrl);
    if ($statusUrl === '') {
        $result['error']   = 'not_configured';
        $result['message'] = 'Zu diesem Auftrag ist keine Status-URL bekannt.';
        return $result;
    }

    $response = imageIntHttpCall($statusUrl, ['timeout' => 30, 'token' => $token]);

    $result['http']    = $response['http'];
    $result['error']   = $response['error'];
    $result['message'] = $response['message'];

    if ($response['ok']) {
        $result['ok']  = true;
        $result['job'] = is_array($response['data']) ? $response['data'] : [];
        return $result;
    }

    if ($response['error'] === 'not_found') {
        $result['expired'] = true;
        $result['message'] = 'Der Bildauftrag ist nicht mehr abrufbar: ImageInt bewahrt Aufträge nur '
            . 'begrenzte Zeit auf (Standard 24 Stunden).';
        return $result;
    }

    if ($response['loading']) {
        $result['message'] = $response['message'] !== ''
            ? $response['message']
            : 'Das Bildmodell lädt noch.';
        return $result;
    }

    if ($result['message'] === '') {
        $result['message'] = 'Der Bildauftrag konnte nicht abgefragt werden.';
    }
    return $result;
}

/**
 * Load a job document via the status URL of a stored job record and cache the
 * PNG once the job is done.
 *
 * @param array<string,mixed> $record Job record with `status_url` and `job_id`.
 *
 * @return array{ok:bool,status:string,stage:string,message:string,expired:bool,
 *               error:string,job:array<string,mixed>,image_url:string}
 */
function imageIntResolveJob(array $record): array
{
    $jobId     = (string) ($record['job_id'] ?? '');
    $statusUrl = (string) ($record['status_url'] ?? '');

    $result = [
        'ok'        => false,
        'status'    => (string) ($record['status'] ?? ''),
        'stage'     => (string) ($record['stage'] ?? ''),
        'message'   => '',
        'expired'   => false,
        'error'     => '',
        'job'       => [],
        'image_url' => (string) ($record['image_url'] ?? ''),
    ];

    // A job whose PNG is already cached needs no round-trip: the image stays
    // visible even after ImageInt has dropped the job. The job document is then
    // gone, so width/height come from the cached file itself and the duration
    // from whatever the caller already knows about the job.
    $cached = $jobId !== '' ? imageIntOutputDir() . '/' . imageIntJobFileName($jobId) : '';
    if ($cached !== '' && is_file($cached)) {
        $job = ['job_id' => $jobId];
        $size = @getimagesize($cached);
        if (is_array($size)) {
            $job['width']  = (int) $size[0];
            $job['height'] = (int) $size[1];
        }
        foreach (['prompt', 'width', 'height', 'duration_ms'] as $key) {
            if (!isset($job[$key]) && isset($record[$key]) && $record[$key] !== '') {
                $job[$key] = $record[$key];
            }
        }
        // Callers that need the exact timings (the notification worker, which
        // reports the render duration in the mail) ask for one enrichment
        // round-trip. The browser's polling path stays round-trip free.
        if (!empty($record['enrich']) && (int) ($job['duration_ms'] ?? 0) <= 0) {
            $enriched = imageIntFetchJob($statusUrl, imageIntToken());
            if ($enriched['ok'] && is_array($enriched['job'])) {
                foreach (['prompt', 'width', 'height', 'seed', 'timings'] as $key) {
                    if (isset($enriched['job'][$key]) && $enriched['job'][$key] !== '') {
                        $job[$key] = $enriched['job'][$key];
                    }
                }
                $job['duration_ms'] = imageIntJobDurationMs($enriched['job']);
            }
        }
        $result['ok']        = true;
        $result['status']    = 'done';
        $result['stage']     = 'done';
        $result['job']       = $job;
        $result['message']   = imageIntStageMessage('done');
        $result['image_url'] = IMAGE_INT_OUTPUT_DIR . '/' . imageIntJobFileName($jobId);
        return $result;
    }

    $fetched = imageIntFetchJob($statusUrl, imageIntToken());
    if ($fetched['expired']) {
        $result['expired'] = true;
        $result['status']  = 'expired';
        $result['error']   = 'not_found';
        $result['message'] = $fetched['message'];
        return $result;
    }
    if (!$fetched['ok']) {
        $result['status']  = (string) ($record['status'] ?? 'running');
        $result['error']   = $fetched['error'] !== '' ? $fetched['error'] : 'unavailable';
        // A status call that ran into its timeout or a dropped connection is
        // not a failed render: the job is still running, the service is just
        // busy. Reporting the raw "Zeitüberschreitung" here would claim a
        // failure while ImageInt keeps computing.
        $result['message'] = in_array($result['error'], ['timeout', 'unreachable'], true)
            ? 'Das Bild wird noch erzeugt. ImageInt antwortet gerade nicht – die Abfrage wird wiederholt.'
            : $fetched['message'];
        return $result;
    }

    $job = $fetched['job'];
    if ($jobId === '') {
        $jobId = (string) ($job['job_id'] ?? '');
    }
    $job['job_id']    = $jobId;
    $job['status_url'] = $statusUrl;
    if (!isset($job['prompt']) || (string) $job['prompt'] === '') {
        $job['prompt'] = (string) ($record['prompt'] ?? '');
    }

    $status = (string) ($job['status'] ?? '');
    $result['job']    = $job;
    $result['status'] = $status;
    $result['stage']  = (string) ($job['stage'] ?? '');

    if ($status === 'done') {
        $relative = imageIntEnsureImage($job);
        if ($relative === '') {
            $result['status']  = 'done';
            $result['error']   = 'image_unavailable';
            $result['message'] = 'Das Bild wurde erzeugt, konnte aber nicht abgerufen werden.';
            return $result;
        }
        $result['ok']        = true;
        $result['image_url'] = $relative;
        $result['message']   = imageIntStageMessage('done');
        return $result;
    }

    if ($status === 'error') {
        $result['error']   = (string) ($job['error'] ?? 'image_error');
        $result['message'] = (string) ($job['message'] ?? 'Die Bildgenerierung ist fehlgeschlagen.');
        return $result;
    }

    $result['ok']      = true;
    $result['message'] = imageIntStageMessage($result['stage'] !== '' ? $result['stage'] : $status);
    return $result;
}

// ── Chat history integration ──────────────────────────────────────────────────

/**
 * Markdown block that shows a finished image in the chat.
 */
function imageIntMarkdown(string $relativeImageUrl): string
{
    return '![Generiertes Bild](' . $relativeImageUrl . ')';
}

/**
 * Find the stored job record for one job id inside a session's message history.
 *
 * The record is persisted on the assistant message that requested the image, so
 * the deep link keeps working after ImageInt has dropped the job and no extra
 * table is needed.
 *
 * @param array<int,array<string,mixed>> $messages
 * @return array<string,mixed>|null
 */
function imageIntFindJobInMessages(array $messages, string $jobId): ?array
{
    if ($jobId === '') {
        return null;
    }
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        $message = $messages[$i];
        if (!is_array($message)) {
            continue;
        }
        $record = $message['image_job'] ?? null;
        if (is_array($record) && (string) ($record['job_id'] ?? '') === $jobId) {
            return $record;
        }
    }
    return null;
}

/**
 * Update the stored job record of a session in place.
 *
 * Used by api/image_status.php once the render is done: the assistant message
 * then carries the local PNG path, so the image is still there when ImageInt
 * has already forgotten the job.
 *
 * @param array<int,array<string,mixed>> $messages
 * @param array<string,mixed>            $patch
 * @return array<int,array<string,mixed>>
 */
function imageIntPatchJobInMessages(array $messages, string $jobId, array $patch): array
{
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        $record = $messages[$i]['image_job'] ?? null;
        if (!is_array($record) || (string) ($record['job_id'] ?? '') !== $jobId) {
            continue;
        }
        $messages[$i]['image_job'] = array_merge($record, $patch);
        break;
    }
    return $messages;
}

/** Whether a message history already contains the given image path. */
function imageIntMessagesContainImage(array $messages, string $relativeImageUrl): bool
{
    if ($relativeImageUrl === '') {
        return false;
    }
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        $content = $message['content'] ?? '';
        if (is_string($content) && str_contains($content, $relativeImageUrl)) {
            return true;
        }
    }
    return false;
}

// ── Notification queue and worker ─────────────────────────────────────────────

/**
 * Record the user's consent and queue the notification mail.
 *
 * The unique key (job_id, user_id) makes the call idempotent: clicking "Ja"
 * twice still produces exactly one mail.
 *
 * @return array{ok:bool,already:bool,error:string,message:string}
 */
function imageIntQueueNotification(string $jobId, int $userId, string $sessionId, string $prompt, string $statusUrl, string $imageUrl): array
{
    if ($jobId === '' || $userId <= 0) {
        return ['ok' => false, 'already' => false, 'error' => 'bad_request', 'message' => 'Unvollständige Benachrichtigungsdaten.'];
    }

    try {
        $db = getDb();
        $existing = $db->prepare(
            'SELECT status FROM image_notifications WHERE job_id = ? AND user_id = ? LIMIT 1'
        );
        $existing->execute([$jobId, $userId]);
        $row = $existing->fetch();

        if ($row !== false) {
            return [
                'ok'      => true,
                'already' => true,
                'error'   => '',
                'message' => $row['status'] === 'sent'
                    ? 'Die Benachrichtigung wurde bereits versendet.'
                    : 'Die Benachrichtigung ist bereits vorgemerkt.',
            ];
        }

        $db->prepare(
            'INSERT INTO image_notifications
                 (job_id, user_id, session_id, prompt, status_url, image_url, status)
             VALUES (?, ?, ?, ?, ?, ?, \'pending\')'
        )->execute([$jobId, $userId, substr($sessionId, 0, 64), $prompt, $statusUrl, $imageUrl]);
    } catch (Throwable $e) {
        return [
            'ok'      => false,
            'already' => false,
            'error'   => 'db_error',
            'message' => 'Die Benachrichtigung konnte nicht vorgemerkt werden.',
        ];
    }

    return ['ok' => true, 'already' => false, 'error' => '', 'message' => ''];
}

/**
 * Open notification rows, oldest first.
 *
 * @return array<int,array<string,mixed>>
 */
function imageIntPendingNotifications(int $limit = 20): array
{
    $limit = max(1, min(200, $limit));
    try {
        $stmt = getDb()->prepare(
            'SELECT n.*, u.username, u.email
               FROM image_notifications n
               LEFT JOIN users u ON u.id = n.user_id
              WHERE n.status = \'pending\'
              ORDER BY n.created_at ASC
              LIMIT ' . $limit
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();
    } catch (Throwable $_e) {
        return [];
    }
    return is_array($rows) ? $rows : [];
}

/**
 * Write a finished render back into the stored job record of its chat session.
 *
 * The notification worker runs from cron and is therefore often the first thing
 * that sees a finished job – typically while no browser is watching. Persisting
 * the result here keeps the chat in step with the mail: image path, dimensions
 * and render duration are then already there when the deep link is opened, and
 * the polling browser finds them even when the PNG was cached by the worker
 * before its own status request.
 *
 * @param array<string,mixed> $job Resolved job document (with `duration_ms`).
 */
function imageIntPersistJobResult(int $userId, string $sessionId, string $jobId, array $job, string $imageUrl): void
{
    if ($userId <= 0 || $jobId === '' || !preg_match('/^[a-f0-9]{8,128}$/', $sessionId)) {
        return;
    }

    $patch = [
        'status'    => 'done',
        'stage'     => 'done',
        'pending'   => false,
        'message'   => imageIntStageMessage('done'),
        'image_url' => $imageUrl,
    ];
    foreach (['width', 'height', 'duration_ms'] as $key) {
        $value = (int) ($job[$key] ?? 0);
        if ($value > 0) {
            $patch[$key] = $value;
        }
    }

    try {
        $session = loadUserConversationSession($sessionId, $userId);
        if ($session === null) {
            return;
        }
        $messages = imageIntPatchJobInMessages($session['messages'], $jobId, $patch);
        saveConversationSession($sessionId, $session['model'], $messages, $userId);
    } catch (Throwable $e) {
        writeLog('warning', 'Bildauftrag ' . $jobId . ': Ergebnis konnte nicht im Chat gespeichert werden – ' . $e->getMessage());
    }
}

/** Update the state of one notification row. */
function imageIntMarkNotification(int $id, string $status, string $error = ''): void
{
    if ($id <= 0) {
        return;
    }
    try {
        $sentAt = $status === 'sent' ? 'NOW(3)' : 'NULL';
        getDb()->prepare(
            'UPDATE image_notifications
                SET status = ?, error = ?, sent_at = ' . $sentAt . '
              WHERE id = ?'
        )->execute([$status, mb_substr($error, 0, 500), $id]);
    } catch (Throwable $_e) {
        // Best effort – the next worker run simply tries again.
    }
}

/**
 * Placeholder values for the consent question and the notification mail.
 *
 * @param array<string,mixed> $job
 * @param array<string,string> $imageUrlOverrides
 * @return array<string,string>
 */
function imageIntTemplateVars(array $job, string $username, string $email, string $sessionId, string $imageUrl = ''): array
{
    $width  = isset($job['width']) ? (int) $job['width'] : 0;
    $height = isset($job['height']) ? (int) $job['height'] : 0;
    $jobId  = (string) ($job['job_id'] ?? '');
    $duration = (string) ($job['duration_label'] ?? '');

    if ($duration === '') {
        $durationMs = (int) ($job['duration_ms'] ?? 0);
        $duration = $durationMs > 0 ? imageIntFormatDuration($durationMs) : 'noch unbekannt';
    }

    return [
        'sitename'  => imageIntSiteName(),
        'username'  => $username !== '' ? $username : 'Nutzer',
        'email'     => $email,
        'prompt'    => (string) ($job['prompt'] ?? ''),
        'chat_url'  => imageIntChatUrl($sessionId, $jobId),
        'image_url' => $imageUrl,
        'duration'  => $duration,
        'width'     => $width > 0 ? (string) $width : '–',
        'height'    => $height > 0 ? (string) $height : '–',
        'job_id'    => $jobId,
    ];
}

/**
 * Send the "your image is ready" mail for one notification row.
 *
 * @param array<string,mixed> $notification Row from image_notifications.
 * @param array<string,mixed> $job          Finished job document.
 * @param string              $imageUrl     Absolute URL of the PNG.
 *
 * @return array{ok:bool,message:string}
 */
function imageIntSendNotificationEmail(array $notification, array $job, string $imageUrl): array
{
    $email = trim((string) ($notification['email'] ?? ''));
    if ($email === '') {
        return ['ok' => false, 'message' => 'Für den Nutzer ist keine E-Mail-Adresse hinterlegt.'];
    }

    $username = trim((string) ($notification['username'] ?? ''));
    $vars = imageIntTemplateVars(
        $job,
        $username,
        $email,
        (string) ($notification['session_id'] ?? ''),
        $imageUrl
    );

    $subject = renderImageNotificationTemplate(getImageNotifyEmailSubject(), $vars);
    $body    = renderImageNotificationTemplate(getImageNotifyEmailBody(), $vars);

    $textBody = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body));
    $htmlBody = '<html><body style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222">'
        . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'))
        . '</body></html>';

    try {
        sendMail($email, $username !== '' ? $username : $email, $subject, $textBody, $htmlBody);
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }

    return ['ok' => true, 'message' => ''];
}

/**
 * Drain the notification queue: poll every open job and send the mail once the
 * render is done.
 *
 * This is the primary delivery path – it runs from cron/CLI and therefore works
 * with the browser tab closed, which a client-side trigger cannot do.
 *
 * @param callable(string):void|null $log
 *
 * @return array{checked:int,sent:int,failed:int,expired:int,waiting:int}
 */
function imageIntProcessNotifications(int $limit = 20, ?callable $log = null): array
{
    $stats = ['checked' => 0, 'sent' => 0, 'failed' => 0, 'expired' => 0, 'waiting' => 0];
    $logger = $log ?? static function (string $message): void {
        writeLog('info', '[image_notify_worker] ' . $message);
    };

    foreach (imageIntPendingNotifications($limit) as $notification) {
        $stats['checked']++;
        $id     = (int) $notification['id'];
        $jobId  = (string) $notification['job_id'];
        $record = [
            'job_id'     => $jobId,
            'status_url' => (string) $notification['status_url'],
            'prompt'     => (string) $notification['prompt'],
            'image_url'  => (string) $notification['image_url'],
            'enrich'     => true,
        ];

        $resolved = imageIntResolveJob($record);

        if ($resolved['expired']) {
            imageIntMarkNotification($id, 'expired', $resolved['message']);
            $stats['expired']++;
            $logger('Auftrag ' . $jobId . ' ist abgelaufen, bevor die Mail rausging.');
            continue;
        }

        if (($resolved['job']['status'] ?? '') === 'error' || $resolved['error'] === 'image_error') {
            $message = $resolved['message'] !== '' ? $resolved['message'] : 'Die Bildgenerierung ist fehlgeschlagen.';
            imageIntMarkNotification($id, 'failed', $message);
            $stats['failed']++;
            $logger('Auftrag ' . $jobId . ' ist fehlgeschlagen: ' . $message);
            continue;
        }

        if (!$resolved['ok'] || $resolved['status'] !== 'done') {
            // Still queued/running or temporarily unreachable – try again next run.
            $stats['waiting']++;
            $logger('Auftrag ' . $jobId . ' läuft noch ('
                . ($resolved['status'] !== '' ? $resolved['status'] : 'unbekannt') . ').');
            continue;
        }

        $job = $resolved['job'];
        if (!isset($job['prompt']) || (string) $job['prompt'] === '') {
            $job['prompt'] = (string) $notification['prompt'];
        }
        $job['duration_ms'] = (int) ($job['duration_ms'] ?? imageIntJobDurationMs($job));
        $job['job_id']      = $jobId;

        // Keep the chat in step with the mail: the worker is often the first to
        // see the finished render, and the browser may never poll it again.
        imageIntPersistJobResult(
            (int) ($notification['user_id'] ?? 0),
            (string) ($notification['session_id'] ?? ''),
            $jobId,
            $job,
            (string) $resolved['image_url']
        );

        $imageUrl = imageIntAbsoluteImageUrl($resolved['image_url']);
        if ($imageUrl === '') {
            // No local copy: fall back to the URL ImageInt reported, so the mail
            // is still useful when LLMInt cannot write to image_output/.
            $imageUrl = (string) $notification['image_url'];
        }

        $sent = imageIntSendNotificationEmail($notification, $job, $imageUrl);
        if ($sent['ok']) {
            imageIntMarkNotification($id, 'sent');
            $stats['sent']++;
            $logger('Benachrichtigung für Auftrag ' . $jobId . ' versendet.');
        } else {
            imageIntMarkNotification($id, 'failed', $sent['message']);
            $stats['failed']++;
            $logger('Benachrichtigung für Auftrag ' . $jobId . ' fehlgeschlagen: ' . $sent['message']);
        }
    }

    return $stats;
}

/**
 * Build the system-prompt block that teaches the text model when to call
 * `generate_image`.
 *
 * Both formulations come from the settings so an administrator can extend the
 * trigger phrases without a deployment.
 */
function buildImageToolSystemPrompt(): string
{
    $trigger    = trim(getImagePromptTriggerText());
    $antiTrigger = trim(getImagePromptAntiTriggerText());
    if ($trigger === '' && $antiTrigger === '') {
        return '';
    }

    $prompt = "Bildgenerierung: Für Bildwünsche steht dir das Tool `generate_image` zur Verfügung.\n";
    if ($trigger !== '') {
        $prompt .= $trigger . "\n";
    }
    if ($antiTrigger !== '') {
        $prompt .= $antiTrigger . "\n";
    }
    return trim($prompt);
}
