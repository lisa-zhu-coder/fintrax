<?php

namespace Tests\Unit\Workforce;

use App\Models\Company;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceTimeControlConfig;
use App\Services\Workforce\TimeControlRulesService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class TimeControlRulesServiceTest extends TestCase
{
    use CreatesWorkforceSchema;

    private TimeControlRulesService $service;

    private Company $company;

    private Store $store;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.timezone' => 'Europe/Madrid',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        date_default_timezone_set('Europe/Madrid');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $role = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->company = Company::create(['name' => 'Empresa Rules']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda A', 'slug' => 'ta']);
        $this->actor = User::create([
            'company_id' => $this->company->id,
            'username' => 'rules_admin',
            'name' => 'Admin',
            'email' => 'rules@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $this->actor->setRelation('role', $role);
        $this->service = new TimeControlRulesService;
    }

    public function test_defaults_match_spec(): void
    {
        $d = $this->service->defaults();
        $this->assertSame('planned', $d['early_arrival']);
        $this->assertSame('punched', $d['late_arrival']);
        $this->assertSame('punched', $d['early_departure']);
        $this->assertSame('planned', $d['late_departure']);
        $this->assertSame(0, $d['rounding_minutes']);
    }

    public function test_early_arrival_uses_planned(): void
    {
        $r = $this->propose('10:00', '16:00', '09:53', '16:00');
        $this->assertSame('planned', $r['meta']['entry_source']);
        $this->assertSame('10:00', $this->local($r['intervals'][0]['start']));
        $this->assertFalse($r['requires_manual']);
    }

    public function test_late_arrival_uses_punched(): void
    {
        $r = $this->propose('10:00', '16:00', '10:08', '16:00');
        $this->assertSame('punched', $r['meta']['entry_source']);
        $this->assertSame('10:08', $this->local($r['intervals'][0]['start']));
    }

    public function test_early_departure_uses_punched(): void
    {
        $r = $this->propose('10:00', '16:00', '10:00', '15:50');
        $this->assertSame('punched', $r['meta']['exit_source']);
        $this->assertSame('15:50', $this->local($r['intervals'][0]['end']));
    }

    public function test_late_departure_uses_planned(): void
    {
        $r = $this->propose('10:00', '16:00', '10:00', '16:12');
        $this->assertSame('planned', $r['meta']['exit_source']);
        $this->assertSame('16:00', $this->local($r['intervals'][0]['end']));
    }

    public function test_tolerance_warns_but_keeps_registered_policy(): void
    {
        $r = $this->propose('10:00', '16:00', '10:03', '16:00');
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, 'dentro de tolerancia')));
        $this->assertSame('10:03', $this->local($r['intervals'][0]['start']));
    }

    public function test_rounding_disabled_by_default_and_simulation_only(): void
    {
        $r = $this->propose('10:00', '16:00', '10:03', '16:07');
        $this->assertSame(0, $r['meta']['rounding_minutes']);
        $this->assertNull($r['meta']['rounding_simulation']);

        $this->service->publish($this->actor, $this->company->id, null, [
            'rounding_minutes' => 5,
            'late_arrival' => 'punched',
            'late_departure' => 'punched',
        ]);
        $r2 = $this->propose('10:00', '16:00', '10:03', '16:07');
        $this->assertSame(5, $r2['meta']['rounding_minutes']);
        $this->assertNotNull($r2['meta']['rounding_simulation']);
        // La propuesta base sigue sin redondear el intervalo.
        $this->assertSame('10:03', $this->local($r2['intervals'][0]['start']));
    }

    public function test_store_override_beats_company_and_versions_freeze_history(): void
    {
        $companyCfg = $this->service->publish($this->actor, $this->company->id, null, [
            'early_arrival' => 'punched',
        ], 'empresa v1');
        $this->assertSame(1, $companyCfg->version);

        $storeCfg = $this->service->publish($this->actor, $this->company->id, $this->store->id, [
            'early_arrival' => 'planned',
        ], 'tienda override');

        $resolved = $this->service->resolvedRules($this->company->id, $this->store->id);
        $this->assertSame('store', $resolved['scope']);
        $this->assertSame('planned', $resolved['rules']['early_arrival']);
        $this->assertSame($storeCfg->id, $resolved['config_id']);

        $v2 = $this->service->publish($this->actor, $this->company->id, $this->store->id, [
            'early_arrival' => 'manual',
        ], 'tienda v2');
        $this->assertSame(2, $v2->version);

        $old = WorkforceTimeControlConfig::query()->find($storeCfg->id);
        $this->assertFalse($old->is_active);
        $this->assertNotNull($old->effective_to);
        // Histórico intacto
        $this->assertSame('planned', $old->rules['early_arrival']);
    }

    public function test_no_plan_does_not_invent_planned_hours(): void
    {
        $r = $this->service->proposeForInterval(
            $this->company->id,
            $this->store->id,
            null,
            [
                'clock_in' => $this->utc('10:00'),
                'clock_out' => $this->utc('16:00'),
            ],
            'Europe/Madrid',
        );
        $this->assertSame('no_plan', $r['meta']['entry_rule']);
        $this->assertSame('10:00', $this->local($r['intervals'][0]['start']));
    }

    public function test_overnight_split_outer_bounds(): void
    {
        $day = '2026-11-07';
        $r = $this->service->proposeForInterval(
            $this->company->id,
            null,
            [
                'starts_at' => $day.' 22:00:00',
                'ends_at' => '2026-11-08 06:00:00',
            ],
            [
                'clock_in' => CarbonImmutable::parse($day.' 21:50:00', 'Europe/Madrid')->utc()->format('Y-m-d\TH:i:s\Z'),
                'clock_out' => CarbonImmutable::parse('2026-11-08 06:10:00', 'Europe/Madrid')->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
            'Europe/Madrid',
        );
        $this->assertSame('22:00', $this->local($r['intervals'][0]['start']));
        $this->assertSame('06:00', $this->local($r['intervals'][0]['end']));
    }

    public function test_manual_policy_requires_review(): void
    {
        $this->service->publish($this->actor, $this->company->id, null, [
            'late_arrival' => 'manual',
        ]);
        $r = $this->propose('10:00', '16:00', '10:20', '16:00');
        $this->assertTrue($r['requires_manual']);
        $this->assertSame('manual', $r['meta']['entry_source']);
    }

    /**
     * @return array<string, mixed>
     */
    private function propose(string $pIn, string $pOut, string $fIn, string $fOut): array
    {
        $day = '2026-11-07';

        return $this->service->proposeForInterval(
            $this->company->id,
            $this->store->id,
            ['starts_at' => $day.' '.$pIn.':00', 'ends_at' => $day.' '.$pOut.':00'],
            ['clock_in' => $this->utc($fIn, $day), 'clock_out' => $this->utc($fOut, $day)],
            'Europe/Madrid',
        );
    }

    private function utc(string $hm, string $day = '2026-11-07'): string
    {
        return CarbonImmutable::parse($day.' '.$hm.':00', 'Europe/Madrid')->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function local(string $iso): string
    {
        return CarbonImmutable::parse($iso)->timezone('Europe/Madrid')->format('H:i');
    }
}
