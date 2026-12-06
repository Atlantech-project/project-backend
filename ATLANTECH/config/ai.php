<?php

/*
 * The Backend's side of the AI job bridge (P3-I2). The Redis connection is `database.redis.ai`.
 */
return [

    /*
     * A QUEUED run is sent again when its last message is older than this and is no longer in its queue (Q2:
     * 30 s threshold + 30 s sweep = a lost message is re-sent within 60 s, NFR-REL-1).
     */
    'requeue_after_seconds' => (int) env('AI_REQUEUE_AFTER_SECONDS', 30),

    /*
     * Rows one sweep handles at most, per part (re-send and stale).
     */
    'sweep_batch_size' => (int) env('AI_SWEEP_BATCH_SIZE', 100),

    /*
     * Used until the AI Team delivers the `run_stale_after_seconds` port setting (CT-18 ⟨AI⟩, Q9); the setting wins
     * when it exists. A run RUNNING longer than this is marked FAILED / TIMEOUT (DEC-04).
     */
    'run_stale_after_seconds' => (int) env('AI_RUN_STALE_AFTER_SECONDS', 1800),

];
