<?php

namespace App\Modules\AiBridge\Mock;

/**
 * What a writer decided for one job: the `status`, `outcome` and `error_category` of the C-06 to send (CT-14), and the
 * result ids that job type adds to it (`entry_window_proposal_id`, `terminal_recommendation_id`, `baplie_file_id`,
 * `validation_result`).
 */
final readonly class MockOutcome
{
    /**
     * @param  array<string, mixed>  $completion
     */
    public function __construct(
        public string $status,
        public ?string $outcome,
        public ?string $errorCategory = null,
        public array $completion = [],
    ) {}

    /**
     * @param  array<string, mixed>  $completion
     */
    public static function done(string $outcome, array $completion = [], ?string $errorCategory = null): self
    {
        return new self('DONE', $outcome, $errorCategory, $completion);
    }

    /**
     * @param  array<string, mixed>  $completion
     */
    public static function failed(string $errorCategory, ?string $outcome = null, array $completion = []): self
    {
        return new self('FAILED', $outcome, $errorCategory, $completion);
    }
}
