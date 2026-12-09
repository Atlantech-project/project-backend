<?php

use App\Modules\AiBridge\Enums\AiJobType;
use App\Modules\AiBridge\Mock\ScenarioResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * P3-I6, CT-19 §2: the vessel tag, then the `mock_scenario` port setting, then the first scenario of the queue.
 */

beforeEach(function () {
    useSchemaDatabase();
    DB::beginTransaction();
    $this->resolver = new ScenarioResolver;
    $this->scenarios = ['WINDOWS_FOUND', 'NO_FEASIBLE_WINDOW', 'ENV_DATA_UNAVAILABLE', 'FAILED'];
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect();
});

function mockScenarioSetting(string $value): void
{
    DB::table('port_settings')->insert(['setting_key' => 'mock_scenario', 'setting_value' => $value, 'value_type' => 'JSON']);
}

it('takes the first scenario of the queue when nothing else says otherwise', function () {
    expect($this->resolver->resolve(AiJobType::Part1Run, 'MSC Aurora', $this->scenarios))->toBe('WINDOWS_FOUND')
        ->and($this->resolver->resolve(AiJobType::Part1Run, null, $this->scenarios))->toBe('WINDOWS_FOUND');
});

it('takes the scenario of the vessel tag first', function () {
    mockScenarioSetting('{"queue:part1": "FAILED"}');

    expect($this->resolver->resolve(AiJobType::Part1Run, 'MSC Aurora [MOCK:NO_FEASIBLE_WINDOW]', $this->scenarios))->toBe('NO_FEASIBLE_WINDOW');
});

it('takes the port setting of the queue when the vessel has no tag', function () {
    mockScenarioSetting('{"queue:part1": "ENV_DATA_UNAVAILABLE", "queue:part2": "FIFO_FALLBACK"}');

    expect($this->resolver->resolve(AiJobType::Part1Run, 'MSC Aurora', $this->scenarios))->toBe('ENV_DATA_UNAVAILABLE');
});

it('lets a tag of another queue fall through to the port setting', function () {
    mockScenarioSetting('{"queue:part1": "FAILED"}');

    expect($this->resolver->resolve(AiJobType::Part1Run, 'MSC Aurora [MOCK:FIFO_FALLBACK]', $this->scenarios))->toBe('FAILED');
});

it('logs an unknown name in the port setting and plays the default', function () {
    mockScenarioSetting('{"queue:part1": "NOT_A_SCENARIO"}');
    Log::spy();

    expect($this->resolver->resolve(AiJobType::Part1Run, 'MSC Aurora', $this->scenarios))->toBe('WINDOWS_FOUND');

    Log::shouldHaveReceived('log')->once();
});

it('ignores a port setting that is not JSON', function () {
    mockScenarioSetting('not json');
    Log::spy();

    expect($this->resolver->resolve(AiJobType::Part1Run, null, $this->scenarios))->toBe('WINDOWS_FOUND');

    Log::shouldHaveReceived('warning')->once();
});
