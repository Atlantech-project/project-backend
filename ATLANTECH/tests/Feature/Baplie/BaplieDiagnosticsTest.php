<?php

use App\Modules\Access\Enums\Role;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Models\User;
use App\Modules\Baplie\Enums\BaplieFileParseStatus;
use App\Modules\Baplie\Enums\BaplieFileStatus;
use App\Modules\Baplie\Enums\BaplieParseIssueSeverity;
use App\Modules\Baplie\Enums\BaplieParseRunOutcome;
use App\Modules\Baplie\Enums\ContainerManifestEntryFullEmpty;
use App\Modules\Baplie\Models\BaplieFile;
use App\Modules\Baplie\Models\BaplieParseIssue;
use App\Modules\Baplie\Models\BaplieParseRun;
use App\Modules\Baplie\Models\ContainerManifestEntry;
use App\Modules\Berthing\Models\BerthingRequest;
use App\Modules\MasterData\Models\Container;
use App\Modules\Shared\Enums\AuditLogAction;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/*
 * P3-H4 reads (FR-BQ-09, FR-BQ-10, FR-AC-15, NFR-SEC-7, AIBD-024): the files with their parse state and issues for Port
 * Authority Staff, and a request's containers for Staff and the owning terminal only. Rolled back after each test.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->staff = makeUserWithRole(Role::PortStaff);
    $this->berthingRequest = BerthingRequest::factory()->create();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function fileOf(?BerthingRequest $berthingRequest = null, array $attributes = []): BaplieFile
{
    $berthingRequest ??= test()->berthingRequest;

    return BaplieFile::factory()->create([
        'vessel_id' => $berthingRequest->vessel_id,
        'berthing_request_id' => $berthingRequest->id,
        'file_hash_sha256' => hash('sha256', uniqid('', true)),
        ...$attributes,
    ])->fresh();
}

function issueOf(BaplieFile $file, BaplieParseIssueSeverity $severity, string $message = 'issue'): BaplieParseIssue
{
    return BaplieParseIssue::factory()->create(['baplie_file_id' => $file->id, 'severity' => $severity, 'message' => $message]);
}

function lineOf(BaplieFile $file, array $attributes = [], ?string $number = null): ContainerManifestEntry
{
    $container = Container::factory()->create($number === null ? [] : ['container_number' => $number]);

    return ContainerManifestEntry::factory()->create([
        'baplie_file_id' => $file->id,
        'container_id' => $container->id,
        'full_empty' => ContainerManifestEntryFullEmpty::Full,
        'port_of_discharge' => 'EGDAM',
        ...$attributes,
    ]);
}

function activeFile(?BerthingRequest $berthingRequest = null): BaplieFile
{
    return fileOf($berthingRequest, ['status' => BaplieFileStatus::Active, 'parse_status' => BaplieFileParseStatus::Parsed]);
}

function terminalUserOf(BerthingRequest $berthingRequest, Role $role = Role::TerminalOfficer): User
{
    return makeUserWithRole($role, [], OrganizationUnit::factory()->create(['terminal_id' => $berthingRequest->requested_terminal_id]));
}

describe('GET /baplie-files', function () {
    it('lists the files newest upload first with the uploader, the vessel, the latest run and the issue counts', function () {
        $older = fileOf(attributes: ['uploaded_at' => '2026-12-01 08:00:00']);
        $newer = fileOf(attributes: ['uploaded_at' => '2026-12-02 08:00:00', 'status' => BaplieFileStatus::Active, 'parse_status' => BaplieFileParseStatus::Parsed]);
        BaplieParseRun::factory()->create(['baplie_file_id' => $newer->id, 'status' => RunStatus::Replaced]);
        $latest = BaplieParseRun::factory()->create([
            'baplie_file_id' => $newer->id,
            'status' => RunStatus::Done,
            'outcome' => BaplieParseRunOutcome::Parsed,
            'container_count' => 12,
            'finished_at' => '2026-12-02 08:01:00',
        ]);
        issueOf($newer, BaplieParseIssueSeverity::Error);
        issueOf($newer, BaplieParseIssueSeverity::Warning);
        issueOf($newer, BaplieParseIssueSeverity::Warning);

        $response = $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files')->assertOk();

        $response->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2])
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.0.uploader.id', $newer->uploaded_by)
            ->assertJsonPath('data.0.vessel.id', $newer->vessel_id)
            ->assertJsonPath('data.0.vessel.imo_number', $newer->vessel->imo_number)
            ->assertJsonPath('data.0.vessel.name', $newer->vessel->name)
            ->assertJsonPath('data.0.latest_parse_run.status', 'DONE')
            ->assertJsonPath('data.0.latest_parse_run.outcome', 'PARSED')
            ->assertJsonPath('data.0.latest_parse_run.container_count', 12)
            ->assertJsonPath('data.0.issue_counts', ['error' => 1, 'warning' => 2])
            ->assertJsonPath('data.1.latest_parse_run', null)
            ->assertJsonPath('data.1.issue_counts', ['error' => 0, 'warning' => 0]);

        expect($latest->id)->toBeGreaterThan(0)
            ->and($response->json('data.0'))->not->toHaveKeys(['storage_path', 'staged_payload']);
    });

    it('lists withdrawn files too', function () {
        $withdrawn = fileOf(attributes: ['status' => BaplieFileStatus::Withdrawn]);

        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files')
            ->assertOk()
            ->assertJsonPath('data.0.id', $withdrawn->id)
            ->assertJsonPath('data.0.status', 'WITHDRAWN');
    });

    it('filters by request, vessel, status and parse status', function () {
        $other = BerthingRequest::factory()->create();
        $mine = fileOf(attributes: ['status' => BaplieFileStatus::Active, 'parse_status' => BaplieFileParseStatus::Parsed]);
        $quarantined = fileOf(attributes: ['parse_status' => BaplieFileParseStatus::Quarantined]);
        $elsewhere = fileOf($other);

        $ids = fn (string $query): array => collect($this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files?'.$query)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids('berthing_request_id='.$other->id))->toBe([$elsewhere->id])
            ->and($ids('vessel_id='.$other->vessel_id))->toBe([$elsewhere->id])
            ->and($ids('status=ACTIVE'))->toBe([$mine->id])
            ->and($ids('parse_status=QUARANTINED'))->toBe([$quarantined->id])
            ->and($ids('berthing_request_id='.$this->berthingRequest->id.'&parse_status=PARSED'))->toBe([$mine->id]);
    });

    it('pages the list', function () {
        fileOf(attributes: ['uploaded_at' => '2026-12-01 08:00:00']);
        $second = fileOf(attributes: ['uploaded_at' => '2026-12-02 08:00:00']);

        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2])
            ->assertJsonPath('data.0.id', $second->id);
    });

    it('does not run more queries for more files', function () {
        fileOf();
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files')->assertOk();
        $few = count(DB::getQueryLog());

        foreach (range(1, 5) as $unused) {
            issueOf(fileOf(), BaplieParseIssueSeverity::Error);
        }
        DB::flushQueryLog();
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files')->assertOk();

        expect(count(DB::getQueryLog()))->toBe($few);
    });

    it('refuses a bad query with 422', function (string $query) {
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files?'.$query)->assertStatus(422);
    })->with(['per_page=0', 'per_page=101', 'page=0', 'status=BOGUS', 'parse_status=BOGUS', 'vessel_id=abc', 'berthing_request_id=0']);

    it('answers 401 without a session and 403 without baplie.manage', function (?Role $role) {
        $this->getJson('/api/v1/baplie-files')->assertUnauthorized();

        if ($role !== null) {
            $this->actingAs(makeUserWithRole($role), 'web')->getJson('/api/v1/baplie-files')->assertForbidden();
        }
    })->with([null, Role::PortGm, Role::TerminalOfficer, Role::TerminalAdmin, Role::MarineSafetyOfficer]);
});

describe('GET /baplie-files/{id}', function () {
    it('returns one file in the list shape', function () {
        $file = fileOf(attributes: ['parse_status' => BaplieFileParseStatus::Quarantined]);
        BaplieParseRun::factory()->create([
            'baplie_file_id' => $file->id,
            'status' => RunStatus::Done,
            'outcome' => BaplieParseRunOutcome::Quarantined,
            'finished_at' => '2026-12-02 08:01:00',
        ]);
        issueOf($file, BaplieParseIssueSeverity::Error);

        $response = $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}")
            ->assertOk()
            ->assertJsonPath('id', $file->id)
            ->assertJsonPath('parse_status', 'QUARANTINED')
            ->assertJsonPath('latest_parse_run.outcome', 'QUARANTINED')
            ->assertJsonPath('issue_counts', ['error' => 1, 'warning' => 0])
            ->assertJsonPath('uploader.id', $file->uploaded_by)
            ->assertJsonPath('vessel.id', $file->vessel_id);

        expect($response->json())->not->toHaveKeys(['storage_path', 'staged_payload']);
    });

    it('does not send the staged payload even when the file has one', function () {
        $file = fileOf(attributes: ['parse_status' => BaplieFileParseStatus::Quarantined, 'staged_payload' => ['lines' => [['container_number' => 'MSCU1234565']]]]);

        $response = $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}")->assertOk();

        expect($response->getContent())->not->toContain('MSCU1234565');
    });

    it('answers 404, 401 and 403', function () {
        $file = fileOf();

        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files/999999999')->assertNotFound();
        $this->actingAs(makeUserWithRole(Role::TerminalOfficer), 'web')->getJson("/api/v1/baplie-files/{$file->id}")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/baplie-files/{$file->id}")->assertUnauthorized();
    });
});

describe('GET /baplie-files/{id}/issues', function () {
    it('lists the issues of that file only, errors first', function () {
        $file = fileOf();
        $warning = issueOf($file, BaplieParseIssueSeverity::Warning, 'a warning');
        $error = issueOf($file, BaplieParseIssueSeverity::Error, 'an error');
        issueOf(fileOf(), BaplieParseIssueSeverity::Error, 'another file');

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}/issues")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0', ['id' => $error->id, 'severity' => 'ERROR', 'segment_ref' => null, 'message' => 'an error'])
            ->assertJsonPath('data.1.id', $warning->id);
    });

    it('filters by severity', function () {
        $file = fileOf();
        issueOf($file, BaplieParseIssueSeverity::Warning);
        $error = issueOf($file, BaplieParseIssueSeverity::Error);

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}/issues?severity=ERROR")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $error->id);
    });

    it('answers 422 for a bad query, 404, 401 and 403', function () {
        $file = fileOf();

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}/issues?severity=INFO")->assertStatus(422);
        $this->actingAs($this->staff, 'web')->getJson("/api/v1/baplie-files/{$file->id}/issues?per_page=0")->assertStatus(422);
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/baplie-files/999999999/issues')->assertNotFound();
        $this->actingAs(terminalUserOf($this->berthingRequest), 'web')->getJson("/api/v1/baplie-files/{$file->id}/issues")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/baplie-files/{$file->id}/issues")->assertUnauthorized();
    });
});

describe('GET /berthing-requests/{id}/containers', function () {
    it('lists the lines of the active file by bay, row and tier', function () {
        $file = activeFile();
        $last = lineOf($file, ['stowage_bay' => 3, 'stowage_row' => 0, 'stowage_tier' => 82], 'MSCU0000003');
        $first = lineOf($file, ['stowage_bay' => 1, 'stowage_row' => 2, 'stowage_tier' => 84, 'weight_kg' => 24500, 'imdg_class' => null], 'MSCU0000001');
        $middle = lineOf($file, ['stowage_bay' => 1, 'stowage_row' => 4, 'stowage_tier' => 82], 'MSCU0000002');

        $response = $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$first->id, $middle->id, $last->id])
            ->and($response->json('data.0'))->toMatchArray([
                'baplie_file_id' => $file->id,
                'container_number' => 'MSCU0000001',
                'full_empty' => 'FULL',
                'weight_kg' => 24500,
                'stowage' => ['bay' => 1, 'row' => 2, 'tier' => 84],
                'port_of_discharge' => 'EGDAM',
                'oog' => null,
            ])
            ->and($response->json('data.0.size_type'))->toHaveKeys(['code', 'length_ft', 'is_high_cube', 'type_group', 'is_reefer', 'teu_factor']);
    });

    it('shows the overhangs of an out of gauge line', function () {
        $file = activeFile();
        lineOf($file, ['oog_over_front_cm' => 30, 'oog_over_height_cm' => 15]);

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertOk()
            ->assertJsonPath('data.0.oog', ['front_cm' => 30, 'back_cm' => null, 'right_cm' => null, 'left_cm' => null, 'height_cm' => 15]);
    });

    it('reads only the active file, not a staged, replaced or withdrawn one nor another request', function () {
        $active = activeFile();
        $mine = lineOf($active);
        foreach ([BaplieFileStatus::Staged, BaplieFileStatus::Replaced, BaplieFileStatus::Withdrawn] as $status) {
            lineOf(fileOf(attributes: ['status' => $status]));
        }
        lineOf(activeFile(BerthingRequest::factory()->create()));

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $mine->id);
    });

    it('answers an empty page when the request has no active file', function () {
        lineOf(fileOf());

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    });

    it('filters by full, empty and missing, where missing is a line without full/empty or without port of discharge', function () {
        $file = activeFile();
        $full = lineOf($file, ['full_empty' => ContainerManifestEntryFullEmpty::Full]);
        $empty = lineOf($file, ['full_empty' => ContainerManifestEntryFullEmpty::Empty]);
        $noFullEmpty = lineOf($file, ['full_empty' => null]);
        $noDischarge = lineOf($file, ['port_of_discharge' => null]);

        $ids = fn (string $query): array => collect($this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers?".$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        expect($ids('full_empty=FULL'))->toBe(collect([$full->id, $noDischarge->id])->sort()->values()->all())
            ->and($ids('full_empty=EMPTY'))->toBe([$empty->id])
            ->and($ids('full_empty=MISSING'))->toBe(collect([$noFullEmpty->id, $noDischarge->id])->sort()->values()->all())
            ->and(ContainerManifestEntry::query()->ofActiveFileOf($this->berthingRequest->id)->incomplete()->pluck('id')->sort()->values()->all())
            ->toBe($ids('full_empty=MISSING'));
    });

    it('searches by container number prefix', function () {
        $file = activeFile();
        $match = lineOf($file, [], 'MSCU1234565');
        lineOf($file, [], 'TEMU7654321');

        $this->actingAs($this->staff, 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers?q=MSCU12")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $match->id);
    });

    it('lets the terminal the request is for read it', function (Role $role) {
        $file = activeFile();
        lineOf($file);

        $this->actingAs(terminalUserOf($this->berthingRequest, $role), 'web')
            ->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    })->with([Role::TerminalOfficer, Role::TerminalAdmin]);

    it('refuses another terminal with 403, sends nothing and audits it', function (Role $role) {
        lineOf(activeFile(), [], 'MSCU1234565');

        $response = $this->actingAs(makeUserWithRole($role), 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")->assertForbidden();

        expect($response->getContent())->not->toContain('MSCU1234565')
            ->and(AuditLog::query()->where('action', AuditLogAction::RejectedAttempt)->count())->toBe(1);
    })->with([Role::TerminalOfficer, Role::TerminalAdmin]);

    it('refuses the port roles that are not staff with 403', function (Role $role) {
        lineOf(activeFile(), [], 'MSCU1234565');

        $response = $this->actingAs(makeUserWithRole($role), 'web')->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")->assertForbidden();

        expect($response->getContent())->not->toContain('MSCU1234565');
    })->with([Role::PortGm, Role::MarineSafetyOfficer, Role::PilotageManager, Role::PilotageOfficer, Role::TugManager, Role::TugOfficer]);

    it('refuses a user with no role and a role without port-state.read', function () {
        $url = "/api/v1/berthing-requests/{$this->berthingRequest->id}/containers";

        $this->actingAs(makeUserWithRole(null), 'web')->getJson($url)->assertForbidden();
        $this->actingAs(makeUserWithRole(Role::TerminalSupervisor), 'web')->getJson($url)->assertForbidden();
    });

    it('refuses the supervisor of the owning terminal, who has no port-state.read', function () {
        lineOf(activeFile(), [], 'MSCU1234565');

        $response = $this->actingAs(terminalUserOf($this->berthingRequest, Role::TerminalSupervisor), 'web')
            ->getJson("/api/v1/berthing-requests/{$this->berthingRequest->id}/containers")
            ->assertForbidden();

        expect($response->getContent())->not->toContain('MSCU1234565');
    });

    it('answers 401, 404 and 422', function () {
        $url = "/api/v1/berthing-requests/{$this->berthingRequest->id}/containers";

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->staff, 'web')->getJson('/api/v1/berthing-requests/999999999/containers')->assertNotFound();
        $this->actingAs($this->staff, 'web')->getJson($url.'?full_empty=BOGUS')->assertStatus(422);
        $this->actingAs($this->staff, 'web')->getJson($url.'?per_page=101')->assertStatus(422);
    });
});
