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

    /*
     * The completion consumer (P3-I3): how long one BLPOP on queue:ai-results waits, and how long one process lives before it
     * exits for the supervisor to start a fresh one.
     */
    'consume_block_seconds' => (int) env('AI_CONSUME_BLOCK_SECONDS', 5),

    'consume_max_time_seconds' => (int) env('AI_CONSUME_MAX_TIME_SECONDS', 3600),

    /*
     * The completion poller takes a finished run only when its `finished_at` is older than this, so the consumer normally wins
     * (Q4: the 5 s SSE budget of NFR-PERF-4; worst-case recovery 5 + 30 = 35 s).
     */
    'completion_poll_grace_seconds' => (int) env('AI_COMPLETION_POLL_GRACE_SECONDS', 5),

    /*
     * How long the Redis key that de-duplicates a VALIDATION or PART3_EVALUATION completion by its `job_id` lives (CT-14).
     */
    'completion_dedupe_ttl_seconds' => (int) env('AI_COMPLETION_DEDUPE_TTL_SECONDS', 86400),

    /*
     * Used until the AI Team seeds the `validation_result_ttl_seconds` port setting (CT-13, CT-18); the setting wins when it exists.
     */
    'validation_result_ttl_seconds' => (int) env('AI_VALIDATION_RESULT_TTL_SECONDS', 600),

    /*
     * The horizon of a Part 2 solve ends this many days after the last confirmed entry window in it (P4-K1 Q3). The worker loads
     * only the occupancy that overlaps the horizon, so a short one hides plans that start after the window.
     */
    'part2_horizon_buffer_days' => (int) env('AI_PART2_HORIZON_BUFFER_DAYS', 7),

];
