<?php

namespace App\Modules\AiBridge\Mock\Writers;

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\CompletionSender;
use App\Modules\AiBridge\Mock\MockJob;
use App\Modules\AiBridge\Mock\MockOutcome;
use RuntimeException;

/**
 * Mock of `w_edi` for `queue:edi` (CT-19 §3, CT-12, CT-15). It does not read the file: it writes a small, fixed manifest of
 * `PARSED`, or the issues of `QUARANTINED` and `REJECTED`, sets `baplie_files.parse_status` and finishes the
 * `baplie_parse_runs` row. It never writes `baplie_files.status`: the Backend makes the file ACTIVE on C-06 (DEC-08).
 */
class EdiWriter extends AbstractRunWriter
{
    /** Containers of the mock manifest. */
    private const CONTAINERS = 3;

    private const ISO_LETTER_VALUES = [
        'A' => 10, 'B' => 12, 'C' => 13, 'D' => 14, 'E' => 15, 'F' => 16, 'G' => 17, 'H' => 18, 'I' => 19, 'J' => 20,
        'K' => 21, 'L' => 23, 'M' => 24, 'N' => 25, 'O' => 26, 'P' => 27, 'Q' => 28, 'R' => 29, 'S' => 30, 'T' => 31,
        'U' => 32, 'V' => 34, 'W' => 35, 'X' => 36, 'Y' => 37, 'Z' => 38,
    ];

    public function jobType(): AiJobType
    {
        return AiJobType::BaplieParse;
    }

    public function scenarios(): array
    {
        return ['PARSED', 'QUARANTINED', 'REJECTED', 'FAILED'];
    }

    public function vesselName(MockJob $job): ?string
    {
        $name = $this->db()->table('baplie_files')->join('vessels', 'vessels.id', '=', 'baplie_files.vessel_id')
            ->where('baplie_files.id', $this->fileId($job))->value('vessels.name');

        return is_string($name) ? $name : null;
    }

    public function write(MockJob $job, string $scenario): ?MockOutcome
    {
        return match ($scenario) {
            'PARSED' => $this->parsed($job),
            'QUARANTINED' => $this->quarantined($job),
            'REJECTED' => $this->rejected($job),
            default => $this->fail($job, 'INTERNAL_ERROR'),
        };
    }

    public function fail(MockJob $job, string $errorCategory): MockOutcome
    {
        $this->setParseStatus($job, 'FAILED');
        $this->finishRun($job, [
            'status' => 'FAILED',
            'error_category' => $errorCategory,
            'retry_count' => 0,
            'result_detail' => json_encode(['failure_reason' => ['error_category' => $errorCategory, 'message' => 'Mock worker failed on purpose']], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::failed($errorCategory, null, ['baplie_file_id' => $this->fileId($job)]);
    }

    private function parsed(MockJob $job): MockOutcome
    {
        $fileId = $this->fileId($job);

        if (! $this->db()->table('container_manifest_entries')->where('baplie_file_id', $fileId)->exists()) {
            $sizeTypeId = $this->db()->table('container_size_types')->orderBy('id')->value('id')
                ?? throw new RuntimeException('No container size type exists; run the ReferenceDataSeeder.');

            foreach (range(1, self::CONTAINERS) as $line) {
                $this->db()->table('container_manifest_entries')->insert([
                    'baplie_file_id' => $fileId,
                    'container_id' => $this->container($this->containerNumber($fileId, $line), $sizeTypeId),
                    'full_empty' => 'FULL',
                    'weight_kg' => 20000 + $line * 1000,
                    'stowage_bay' => $line,
                    'stowage_row' => 2,
                    'stowage_tier' => 82,
                    'port_of_load' => 'CNSHA',
                    'port_of_discharge' => 'EGDAM',
                ]);
            }
        }

        $this->setParseStatus($job, 'PARSED');
        $this->finishRun($job, [
            'status' => 'DONE',
            'outcome' => 'PARSED',
            'retry_count' => 0,
            'container_count' => self::CONTAINERS,
            'result_detail' => json_encode([
                'container_count' => self::CONTAINERS,
                'discharged_here_count' => self::CONTAINERS,
                'issue_counts' => ['ERROR' => 0, 'WARNING' => 0],
                'vessel_fields_filled' => [],
                'parse_time_ms' => 800,
                'failure_reason' => null,
            ], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::done('PARSED', ['baplie_file_id' => $fileId]);
    }

    private function quarantined(MockJob $job): MockOutcome
    {
        $fileId = $this->fileId($job);

        $this->issue($fileId, 'ERROR', 'LOC+147+0010282', 'Mock scenario: duplicate container number in the file');
        $this->issue($fileId, 'WARNING', 'TDT', 'Mock scenario: vessel name differs from the vessel of the request');

        $this->db()->table('baplie_files')->where('id', $fileId)->update([
            'parse_status' => 'QUARANTINED',
            'staged_payload' => json_encode([
                'format_version' => '1.0',
                'vessel' => ['imo_number' => null, 'name' => $this->vesselName($job), 'call_sign' => null, 'voyage_number' => null, 'loading_voyage_numbers' => []],
                'lines' => [[
                    'line_no' => 1,
                    'segment_ref' => 'LOC+147+0010282',
                    'container_number' => $this->containerNumber($fileId, 1),
                    'iso_size_type' => null,
                    'full_empty' => 'FULL',
                    'weight_kg' => 21000,
                    'imdg_class' => null,
                    'oog' => ['front_cm' => null, 'back_cm' => null, 'right_cm' => null, 'left_cm' => null, 'height_cm' => null],
                    'reefer_set_temperature' => null,
                    'stowage' => ['bay' => 1, 'row' => 2, 'tier' => 82],
                    'port_of_load' => 'CNSHA',
                    'port_of_discharge' => 'EGDAM',
                    'issues' => [['severity' => 'ERROR', 'code' => 'DUPLICATE_CONTAINER', 'message' => 'Container number appears twice in the file']],
                ]],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->finishRun($job, [
            'status' => 'DONE',
            'outcome' => 'QUARANTINED',
            'retry_count' => 0,
            'container_count' => 0,
            'result_detail' => json_encode(['container_count' => 0, 'issue_counts' => ['ERROR' => 1, 'WARNING' => 1], 'vessel_fields_filled' => [], 'failure_reason' => null], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::done('QUARANTINED', ['baplie_file_id' => $fileId]);
    }

    private function rejected(MockJob $job): MockOutcome
    {
        $fileId = $this->fileId($job);

        $this->issue($fileId, 'ERROR', 'UNH', 'Unsupported BAPLIE version: BAPLIE:D:00A:UN. Supported: SMDG 2.2.1 (D.95B), SMDG 3.1.1 (D.13B)');
        $this->setParseStatus($job, 'FAILED');
        $this->finishRun($job, [
            'status' => 'DONE',
            'outcome' => 'REJECTED',
            'retry_count' => 0,
            'result_detail' => json_encode(['issue_counts' => ['ERROR' => 1, 'WARNING' => 0], 'failure_reason' => null], JSON_THROW_ON_ERROR),
            'worker_version' => CompletionSender::WORKER_VERSION,
        ]);

        return MockOutcome::done('REJECTED', ['baplie_file_id' => $fileId]);
    }

    /**
     * Read from the run row, not the payload: a message that failed validation has no usable payload.
     */
    private function fileId(MockJob $job): int
    {
        return (int) $this->db()->table('baplie_parse_runs')->where('id', $job->runId)->value('baplie_file_id');
    }

    private function setParseStatus(MockJob $job, string $status): void
    {
        $this->db()->table('baplie_files')->where('id', $this->fileId($job))->update(['parse_status' => $status]);
    }

    private function issue(int $fileId, string $severity, string $segmentRef, string $message): void
    {
        $this->db()->table('baplie_parse_issues')->insert([
            'baplie_file_id' => $fileId,
            'severity' => $severity,
            'segment_ref' => $segmentRef,
            'message' => $message,
        ]);
    }

    /**
     * A new container number only: an existing one is not changed (CT-12, DEC-08).
     */
    private function container(string $number, int $sizeTypeId): int
    {
        return (int) ($this->db()->table('containers')->where('container_number', $number)->value('id')
            ?? $this->db()->table('containers')->insertGetId(['container_number' => $number, 'size_type_id' => $sizeTypeId]));
    }

    /**
     * A valid ISO 6346 number made from the file id, so the same file always gets the same containers.
     */
    private function containerNumber(int $fileId, int $line): string
    {
        $base = 'MCKU'.str_pad((string) (($fileId * 10 + $line) % 1000000), 6, '0', STR_PAD_LEFT);
        $sum = 0;

        foreach (str_split($base) as $position => $character) {
            $sum += (ctype_alpha($character) ? self::ISO_LETTER_VALUES[$character] : (int) $character) * (2 ** $position);
        }

        return $base.(($sum % 11) % 10);
    }
}
