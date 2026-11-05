<?php

namespace Tests\Unit\Workforce;

use App\Services\Workforce\PunchStateMachine;
use PHPUnit\Framework\TestCase;

class PunchStateMachineTest extends TestCase
{
    public function test_contract_vectors(): void
    {
        $path = dirname(__DIR__, 3).'/docs/workforce/state-machine-contract.json';
        $this->assertFileExists($path);
        $contract = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $machine = new PunchStateMachine();

        foreach ($contract['cases'] as $case) {
            if (($case['mode'] ?? 'resolve') === 'applyEvent') {
                $result = $machine->applyEvent($case['status'], $case['event_type']);
            } else {
                $result = $machine->resolve($case['status'], $case['intent']);
            }

            $expect = $case['expect'];
            $this->assertSame($expect['ok'], $result->ok, $case['id'].' ok');
            if (array_key_exists('error_code', $expect)) {
                $this->assertSame($expect['error_code'], $result->errorCode, $case['id'].' code');
            }
            if (array_key_exists('event_type', $expect)) {
                $this->assertSame($expect['event_type'], $result->eventType, $case['id'].' type');
            }
            if (array_key_exists('next_status', $expect)) {
                $this->assertSame($expect['next_status'], $result->nextStatus, $case['id'].' status');
            }
            if (array_key_exists('requires_choice', $expect)) {
                $this->assertSame($expect['requires_choice'], $result->requiresChoice, $case['id'].' choice');
            }
            if (array_key_exists('opens_new_workday', $expect)) {
                $this->assertSame($expect['opens_new_workday'], $result->opensNewWorkday, $case['id'].' open');
            }
            if (array_key_exists('closes_workday', $expect)) {
                $this->assertSame($expect['closes_workday'], $result->closesWorkday, $case['id'].' close');
            }
        }
    }

    public function test_multiple_breaks_cycle(): void
    {
        $m = new PunchStateMachine();
        $s = 'none';
        $s = $m->resolve($s, 'arrival')->nextStatus;
        $this->assertSame('working', $s);
        $s = $m->resolve($s, 'departure_break')->nextStatus;
        $this->assertSame('on_break', $s);
        $s = $m->resolve($s, 'arrival')->nextStatus;
        $this->assertSame('working', $s);
        $s = $m->resolve($s, 'departure_break')->nextStatus;
        $this->assertSame('on_break', $s);
        $s = $m->resolve($s, 'arrival')->nextStatus;
        $this->assertSame('working', $s);
        $end = $m->resolve($s, 'departure_end');
        $this->assertTrue($end->ok);
        $this->assertSame('closed', $end->nextStatus);
    }
}
