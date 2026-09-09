<?php

declare(strict_types=1);

return [
    'keystroke_analytics' => [
        'enabled' => (bool) env('CBT_KEYSTROKE_ENABLED', true),
        'min_char_threshold' => (int) env('CBT_KEYSTROKE_MIN_CHARS', 150),
        'anomaly_threshold_score' => (float) env('CBT_KEYSTROKE_ANOMALY_THRESHOLD', 50),
        'long_pause_ms' => (int) env('CBT_KEYSTROKE_LONG_PAUSE_MS', 2000),
        'baseline_min_samples' => (int) env('CBT_KEYSTROKE_BASELINE_MIN_SAMPLES', 3),
        'max_payload_bytes' => (int) env('CBT_KEYSTROKE_MAX_PAYLOAD_BYTES', 16384),
    ],
];
