<?php
declare(strict_types=1);

/**
 * api/image_benchmark.php
 *
 * Reproducible image-generation benchmark, executable from two places:
 *
 *  - Admin UI: POST from the "Bildgenerierung" page (session + CSRF), answers
 *    JSON with per-image generation times, statistics and hardware metadata.
 *  - CLI (e.g. in a container): `php api/image_benchmark.php --runs=2
 *    --size=512x512 --format=text`. Uses IMAGEINT_URL / IMAGEINT_TOKEN from
 *    the environment and needs no database when --model is provided.
 *
 * The benchmark uses a fixed prompt, canvas, seed and steps, disables the
 * enhancer by default and discards warm-up runs. Time per image comes from the
 * image server's render timings (fallback: job total). The result records the
 * model, quantisation, device, GPU and host details so machines can be compared.
 *
 * Web parameters (POST):
 *   runs (1-10), warmup (0-3), size, seed, steps, model, prompt, enhance
 *
 * CLI options (defaults from imageIntBenchmarkDefaults()):
 *   --runs=2 --warmup=1 --size=512x512 --seed=42 --steps=0
 *   --model=Qwen/Qwen-Image-2.1-Turbo --prompt="…" --enhance=0
 *   --format=text|json
 */

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if (!isset($_SESSION['admin_id'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Nicht authentifiziert.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Nur POST erlaubt.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $sent = (string) ($_POST['csrf_token'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Ungültiger CSRF-Token. Bitte die Seite neu laden.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // A CPU benchmark over several images can take minutes; the admin request
    // waits for it and reports the complete result at the end.
    @set_time_limit(0);
    ignore_user_abort(true);
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../lib/image_generation.php';

$defaults = imageIntBenchmarkDefaults();

if ($isCli) {
    $options = [];
    foreach (($_SERVER['argv'] ?? []) as $argument) {
        if (preg_match('/^--([a-z0-9_-]+)(?:=(.*))?$/i', (string) $argument, $match) === 1) {
            $options[(string) $match[1]] = $match[2] ?? '1';
        }
    }
    $result = imageIntBenchmark([
        'runs'    => (int) ($options['runs'] ?? $defaults['runs']),
        'warmup'  => (int) ($options['warmup'] ?? $defaults['warmup']),
        'size'    => (string) ($options['size'] ?? $defaults['size']),
        'seed'    => (int) ($options['seed'] ?? $defaults['seed']),
        'steps'   => (int) ($options['steps'] ?? $defaults['steps']),
        'model'   => (string) ($options['model'] ?? ''),
        'prompt'  => (string) ($options['prompt'] ?? ''),
        'enhance' => isset($options['enhance']) && (string) $options['enhance'] !== '0',
    ]);

    $format = strtolower(trim((string) ($options['format'] ?? 'text')));
    if ($format === 'json') {
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } else {
        echo imageIntBenchmarkSummaryText($result), "\n";
    }
    exit(!empty($result['ok']) ? 0 : 1);
}

$result = imageIntBenchmark([
    'runs'    => (int) ($_POST['runs'] ?? $defaults['runs']),
    'warmup'  => (int) ($_POST['warmup'] ?? $defaults['warmup']),
    'size'    => (string) ($_POST['size'] ?? $defaults['size']),
    'seed'    => (int) ($_POST['seed'] ?? $defaults['seed']),
    'steps'   => (int) ($_POST['steps'] ?? $defaults['steps']),
    'model'   => (string) ($_POST['model'] ?? ''),
    'prompt'  => (string) ($_POST['prompt'] ?? ''),
    'enhance' => !empty($_POST['enhance']),
]);

if (!empty($result['ok'])) {
    $summary = $result['benchmark']['summary']['generation_seconds'] ?? [];
    writeLog(
        'info',
        'Bildgenerierung: Benchmark abgeschlossen – Modell '
        . (string) ($result['benchmark']['parameters']['model'] ?? '?')
        . ', Median ' . number_format((float) ($summary['median'] ?? 0), 3, ',', '.')
        . ' s/Bild über ' . (int) ($result['benchmark']['summary']['count'] ?? 0) . ' Durchläufe.'
    );
} else {
    writeLog(
        $result['loading'] ?? false ? 'info' : 'warning',
        'Bildgenerierung: Benchmark nicht abgeschlossen – '
        . (string) ($result['message'] ?? $result['error'] ?? 'unbekannter Fehler')
    );
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
