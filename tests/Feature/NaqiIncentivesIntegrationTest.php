<?php

namespace Tests\Feature;

use App\Models\DynamicsUser;
use App\Models\NaqiIncentiveRecord;
use App\Models\Setting;
use App\Services\NaqiIncentivesSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * End-to-end check of the Naqi Incentives integration with Naqi and
 * Dynamics faked over HTTP. Record shapes follow the integration guide's
 * section 4 example.
 */
class NaqiIncentivesIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected const PN = 'S-00012345';

    protected array $novemberRows;

    /** @var array<int, string> request log: "path If-None-Match" */
    protected array $naqiCalls = [];

    protected bool $naqiKeyExpired = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Riyadh'));

        // No Firebase service-account file in the repo; FCM is not under test.
        $this->mock(\Kreait\Firebase\Contract\Messaging::class);

        config([
            'services.naqi_incentives.api_key' => 'naqi_ik_test_key',
            'services.naqi_incentives.base_url' => 'https://reports.naqi.sa/api/integrations/v1',
            'services.dynamics365.resource' => 'https://dyn.test',
            'services.dynamics365.tenant_id' => 'tenant',
            'services.dynamics365.client_id' => 'client',
            'services.dynamics365.client_secret' => 'secret',
            'services.taqnyat.bearer_token' => 'taq',
        ]);

        $this->novemberRows = [
            $this->record('2026-11:ts:id:'.self::PN, 'final', 2500.5, 2250.5),
            $this->record('2026-11:tp:id:'.self::PN, 'q', 900.25, null, 'tp'),
            $this->record('2026-11:ts:id:S-99999999', 'paid', 7000, 7000, 'ts', 'S-99999999'),
        ];

        $this->fakeHttp();
    }

    protected function record(string $id, string $status, float $incentive, ?float $approved, string $report = 'ts', string $pn = self::PN): array
    {
        return [
            'recordId' => $id,
            'month' => '2026-11', 'program' => 'sales', 'section' => 'installation',
            'reportKey' => $report, 'reportTitle' => 'فنيي المبيعات', 'track' => 'المبيعات',
            'subject' => ['kind' => 'personnel_number', 'personnelNumbers' => [$pn], 'name' => 'موظف تجريبي'],
            'incentiveSar' => $incentive, 'revenueSar' => 100000,
            'values' => ['region' => 'الوسطى', 'days' => 26, 'abs' => 1, 'rev' => 100000, 'bonus' => $incentive],
            'approval' => ['status' => $status, 'statusLabel' => 'x', 'waitingFor' => $status === 'final' ? 'fin' : $status,
                'approvedSar' => $approved, 'steps' => [['at' => '2026-11-30', 'action' => 'approve', 'amountSar' => $approved]]],
            'contentHash' => md5($id.$status.$incentive),
        ];
    }

    protected function fakeHttp(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'aad', 'expires_in' => 3599, 'token_type' => 'Bearer']);
            }
            if (str_contains($url, 'dyn.test')) {
                return Http::response(['MobileVersionErr' => false, 'Status' => true, 'Error' => null, 'Code' => 200, 'IsManager' => false,
                    'Data' => ['Mobile' => '966500000000', 'Token' => '{TOKEN-1}', 'Worker' => strtolower(self::PN), 'Email' => 'tech@naqi.sa'],
                    'UserServicesAccessList' => ['ServicesList' => []]]);
            }
            if (str_contains($url, 'taqnyat')) {
                return Http::response(['statusCode' => 201]);
            }

            // ---- Naqi ----
            if ($this->naqiKeyExpired) {
                return Http::response(['title' => 'Key expired', 'status' => 401, 'code' => 'KEY_EXPIRED', 'requestId' => 'rq9'], 401);
            }
            $this->assertSame('Bearer naqi_ik_test_key', $request->header('Authorization')[0]);
            $this->assertStringStartsWith('naqi-ess-', $request->header('X-Request-Id')[0]);
            $inm = $request->header('If-None-Match')[0] ?? '';
            $path = parse_url($url, PHP_URL_PATH);
            $this->naqiCalls[] = trim($path.' '.$inm);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            if (str_ends_with($path, '/incentives/months')) {
                return Http::response(['data' => ['2026-12', '2026-11', '2026-10'], 'meta' => []]);
            }
            if (str_ends_with($path, '/incentives/records')) {
                $rows = $q['month'] === '2026-11' ? $this->novemberRows : [];
                $etag = '"'.md5(json_encode($rows)).'"';
                if ($inm === $etag) {
                    return Http::response('', 304);
                }

                return Http::response(['data' => $rows, 'meta' => ['dataVersion' => 'v7', 'dataAsOf' => '2026-12-03T08:00:00Z',
                    'approvalsAsOf' => '2026-12-03T08:59:00Z', 'next' => null]], 200, ['ETag' => $etag]);
            }
            if (str_ends_with($path, '/incentives/schema')) {
                return Http::response(['$defs' => ['values_ts' => ['properties' => [
                    'region' => ['type' => 'string'], 'days' => ['type' => 'number'],
                    'rev' => ['type' => 'number', 'x-unit' => 'SAR'], 'bonus' => ['type' => 'number', 'x-unit' => 'SAR'],
                ]]]], 200, ['ETag' => '"s1"']);
            }
            if (str_ends_with($path, '/incentives/activity')) {
                $this->assertSame('field,customer_service', $q['actorScopes']);

                return Http::response(['data' => [[
                    'activityId' => "{$q['grain']}:".self::PN.':2026-12-01', 'personnelNumber' => self::PN,
                    'periodStart' => '2026-12-01', 'periodEnd' => '2026-12-01', 'coveredFrom' => '2026-12-01', 'coveredTo' => '2026-12-01',
                    'workDays' => 1, 'revenueSar' => 1234.56, 'completedUnits' => 3, 'name' => 'موظف تجريبي', 'region' => 'الوسطى',
                ]], 'meta' => []]);
            }
            if (str_ends_with($path, '/ping')) {
                return Http::response(['data' => ['system' => 'it', 'keyPrefix' => 'naqi_ik_ab', 'scopes' => ['incentives:read']]]);
            }

            return Http::response(['type' => 'urn:naqi:integrations:problem:invalid-query', 'title' => 'The request parameters are not valid',
                'status' => 400, 'code' => 'INVALID_QUERY', 'requestId' => 'r1', 'invalidParams' => [['name' => 'x', 'reason' => 'bad']]], 400,
                ['Content-Type' => 'application/problem+json']);
        });
    }

    protected function login(): void
    {
        $this->postJson('/api/v1/auth/dynamics-login', ['email' => 'tech@naqi.sa', 'password' => 'pw'])->assertOk();
    }

    public function test_login_records_personnel_number_and_token_hash_only(): void
    {
        $this->login();

        $user = DynamicsUser::where('email', 'tech@naqi.sa')->first();
        $this->assertSame(self::PN, $user->personnel_number);                       // upper-cased
        $this->assertSame(hash('sha256', '{TOKEN-1}'), $user->dynamics_token_hash);  // never the raw token
    }

    public function test_sync_then_app_sees_only_own_records_with_amounts_hidden_until_approved(): void
    {
        $this->login();
        $this->artisan('naqi-incentives:sync')->assertExitCode(0);

        $this->assertSame(3, NaqiIncentiveRecord::count());

        $res = $this->postJson('/api/v1/dynamics/incentives', ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}', 'month' => '2026-11'])
            ->assertOk()->json('data');

        $this->assertCount(2, $res['records']);                                     // not S-99999999's
        $this->assertSame(2250.5, $res['summary']['approved_total_sar']);
        $this->assertNull($res['summary']['expected_total_sar']);                   // setting defaults to hidden
        $this->assertSame('2026-12-03T08:59:00Z', $res['snapshot']['2026-11']['approvals_as_of']);

        $byStatus = collect($res['records'])->keyBy(fn ($r) => $r['approval']['status']);
        $this->assertSame(2500.5, $byStatus['final']['incentive_sar']);
        $this->assertSame(2250.5, $byStatus['final']['approved_sar']);
        $this->assertNull($byStatus['q']['incentive_sar']);
        $this->assertNull($byStatus['q']['approved_sar']);
        // tp has no schema entry -> money columns unknown -> values withheld entirely
        $this->assertSame([], $byStatus['q']['values']);
        $this->assertArrayNotHasKey('approvedSar', $byStatus['q']['approval']['details']);
    }

    public function test_setting_reveals_unapproved_amounts(): void
    {
        Setting::updateOrCreate(['key' => 'incentives_show_unapproved'], ['value' => 'true', 'type' => 'boolean', 'is_public' => false]);
        $this->login();
        $this->artisan('naqi-incentives:sync')->assertExitCode(0);

        $res = $this->postJson('/api/v1/dynamics/incentives', ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}', 'month' => '2026-11'])->json('data');

        $this->assertSame(3400.75, $res['summary']['expected_total_sar']);
        $this->assertSame(26, collect($res['records'])->firstWhere('approval.status', 'q')['values']['days']);
    }

    public function test_hidden_values_drop_only_sar_columns_when_schema_known(): void
    {
        $this->novemberRows[1]['reportKey'] = 'ts';
        $this->login();
        $this->artisan('naqi-incentives:sync')->assertExitCode(0);

        $res = $this->postJson('/api/v1/dynamics/incentives', ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}', 'month' => '2026-11'])->json('data');
        $q = collect($res['records'])->firstWhere('approval.status', 'q');

        $this->assertSame(['region' => 'الوسطى', 'days' => 26, 'abs' => 1], $q['values']);
    }

    public function test_wrong_token_or_other_employees_record_is_rejected(): void
    {
        $this->login();
        $this->artisan('naqi-incentives:sync')->assertExitCode(0);

        $this->postJson('/api/v1/dynamics/incentives', ['email' => 'tech@naqi.sa', 'token' => 'nope'])->assertStatus(401);

        $this->postJson('/api/v1/dynamics/incentives/detail', ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}', 'record_id' => '2026-11:ts:id:S-99999999'])
            ->assertStatus(404);
        $this->postJson('/api/v1/dynamics/incentives/detail', ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}', 'record_id' => '2026-11:ts:id:'.self::PN])
            ->assertOk()->assertJsonPath('data.record_id', '2026-11:ts:id:'.self::PN);
    }

    public function test_second_sync_uses_etag_and_full_pull_deletes_vanished_records(): void
    {
        $sync = app(NaqiIncentivesSyncService::class);

        $this->assertSame('updated', $sync->syncMonth('2026-11')['status']);
        $this->assertSame('unchanged', $sync->syncMonth('2026-11')['status']);         // 304
        $this->assertStringContainsString('"', end($this->naqiCalls));                  // If-None-Match was sent

        array_pop($this->novemberRows);                                                  // a record disappears upstream
        $result = $sync->syncMonth('2026-11');
        $this->assertSame(['status' => 'updated', 'rows' => 2, 'upserted' => 0, 'deleted' => 1], $result);
        $this->assertSame(2, NaqiIncentiveRecord::count());
    }

    public function test_months_activity_and_schema_endpoints(): void
    {
        $this->login();
        $this->artisan('naqi-incentives:sync')->assertExitCode(0);
        $body = ['email' => 'tech@naqi.sa', 'token' => '{TOKEN-1}'];

        $this->postJson('/api/v1/dynamics/incentives/months', $body)
            ->assertOk()->assertJsonPath('data.months.0', ['month' => '2026-11', 'records_count' => 2]);

        $this->postJson('/api/v1/dynamics/incentives/activity', $body + ['grain' => 'week'])
            ->assertOk()->assertJsonPath('data.rows.0.revenue_sar', 1234.56)->assertJsonPath('data.from', '2026-12-01');

        $this->postJson('/api/v1/dynamics/incentives/schema', $body)->assertOk()->assertJsonStructure(['data' => ['schema']]);

        $this->postJson('/api/v1/dynamics/incentives', $body + ['from' => '2025-01', 'to' => '2026-11'])->assertStatus(422);
    }

    public function test_naqi_error_marks_sync_failed_and_keeps_old_data(): void
    {
        $sync = app(NaqiIncentivesSyncService::class);
        $sync->syncMonth('2026-11');

        $this->naqiKeyExpired = true;
        $result = $sync->syncMonth('2026-11', force: true);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('KEY_EXPIRED', $result['code']);
        $this->assertSame(3, NaqiIncentiveRecord::count());
    }
}
