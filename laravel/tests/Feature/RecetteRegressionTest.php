<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Non-régression des anomalies trouvées par la recette du 11/12/2026
 * (F01-F10 de l'audit de septembre et anomalies B10-B16).
 */
class RecetteRegressionTest extends TestCase
{
    use DatabaseTransactions;

    private array $u = [];

    private array $geo = [];

    private int $kpi;

    private int $manualKpi;

    protected function setUp(): void
    {
        parent::setUp();
        $t = strtoupper(substr(uniqid(), -6));
        $country = DB::table('crm_ref_countries')->insertGetId(['code' => "T{$t}", 'name' => "Pays {$t}"]);
        $region = DB::table('crm_ref_regions')->insertGetId(['code' => "R{$t}", 'name' => "Région {$t}", 'country_id' => $country]);
        $region2 = DB::table('crm_ref_regions')->insertGetId(['code' => "S{$t}", 'name' => "Région bis {$t}", 'country_id' => $country]);
        $department = DB::table('crm_ref_departments')->insertGetId(['code' => "D{$t}", 'name' => "Département {$t}", 'region_id' => $region]);
        $city = DB::table('crm_ref_cities')->insertGetId(['name' => "Ville {$t}", 'department_id' => $department]);
        $this->geo = ['region_id' => $region, 'department_id' => $department, 'city_id' => $city, 'other_region' => $region2];
        $job = DB::table('job_descriptions')->insertGetId(['title' => "Commercial {$t}", 'role_category' => 'COMMERCIAL']);
        $limited = DB::table('job_descriptions')->insertGetId(['title' => "Adjoint {$t}", 'role_category' => 'DIRECTION']);
        foreach (['objectives', 'missions', 'institutions', 'opportunities', 'reports'] as $f) {
            DB::table('job_feature_permissions')->insert(['job_description_id' => $job, 'module_id' => 'crm', 'feature_id' => $f, 'can_view' => 1, 'can_create' => 1, 'can_update' => 1]);
        }
        DB::table('job_feature_permissions')->insert(['job_description_id' => $limited, 'module_id' => 'crm', 'feature_id' => 'opportunities', 'can_view' => 1, 'can_create' => 1, 'can_update' => 1, 'can_view_all' => 1, 'can_reorganize' => 0]);
        $hash = password_hash('Test-password-123!', PASSWORD_BCRYPT, ['cost' => 4]);
        foreach (['A' => ['COMMERCIAL', $job, $city], 'B' => ['COMMERCIAL', $job, $city], 'DIR' => ['DIRECTION', null, null], 'LIM' => ['DIRECTION', $limited, null]] as $k => [$role, $jd, $base]) {
            $id = DB::table('users')->insertGetId([
                'username' => strtolower("r-{$k}-{$t}"), 'password' => $hash, 'full_name' => "Test {$k} {$t}", 'email' => strtolower("r-{$k}-{$t}@example.test"),
                'role' => $role, 'is_active' => 1, 'is_verified' => 1, 'job_description_id' => $jd, 'base_city_id' => $base,
            ]);
            $this->u[$k] = (array) DB::selectOne('SELECT * FROM users WHERE id=?', [$id]);
        }
        $domain = DB::table('objectif_domaines')->insertGetId(['code' => "DOM{$t}", 'name' => "Domaine {$t}"]);
        $this->kpi = DB::table('kpis')->insertGetId(['code' => "K{$t}", 'name' => "Missions {$t}", 'domain_id' => $domain, 'type' => 'QUANTITATIVE', 'unit' => 'u', 'calculation_source' => 'MISSIONS']);
        $this->manualKpi = DB::table('kpis')->insertGetId(['code' => "M{$t}", 'name' => "Manuel {$t}", 'domain_id' => $domain, 'type' => 'MANUAL', 'unit' => 'u', 'calculation_source' => 'MANUAL']);
    }

    private function as(string $k): static
    {
        $token = app(JwtService::class)->createAccessToken($this->u[$k], 'mobile_pwa');

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    private function id(string $k): int
    {
        return (int) $this->u[$k]['id'];
    }

    private function objective(int $kpi, string $owner = 'A', float $target = 10): int
    {
        $id = $this->as('DIR')->postJson('/api/v1/objectives', ['title' => 'Obj '.uniqid(), 'period_type' => 'MONTHLY', 'start_date' => date('Y-m-d', strtotime('-5 days')),
            'end_date' => date('Y-m-d', strtotime('+25 days')), 'domain_id' => DB::table('kpis')->where('id', $kpi)->value('domain_id'), 'kpi_id' => $kpi, 'target_value' => $target, 'responsible_id' => $this->id($owner)])->assertCreated()->json('id');
        $this->as('DIR')->postJson("/api/v1/objectives/{$id}/submit")->assertOk();
        $this->as('DIR')->postJson("/api/v1/objectives/{$id}/validate", ['action' => 'VALIDATE'])->assertOk();

        return $id;
    }

    private function institution(): int
    {
        return $this->as('A')->postJson('/api/v1/institutions', ['name' => 'Inst '.uniqid(), 'type' => 'PROSPECT'] + array_slice($this->geo, 0, 3))->assertCreated()->json('id');
    }

    private function validatedOpportunity(): int
    {
        $opp = $this->as('A')->postJson('/api/v1/opportunities', ['institution_id' => $this->institution(), 'title' => 'Opp', 'need_description' => 'Besoin', 'estimated_amount' => 1000])->assertCreated()->json('id');
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/submit")->assertOk();
        $this->as('DIR')->postJson("/api/v1/opportunities/{$opp}/validate")->assertOk();

        return $opp;
    }

    private function due(): string
    {
        return date('Y-m-d\TH:i', strtotime('+5 days'));
    }

    public function test_f01_closed_objective_results_are_frozen(): void
    {
        $o = $this->objective($this->manualKpi);
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/record-manual-performance", ['value' => 7, 'comments' => 'Saisie'])->assertOk();
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/close")->assertOk();
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/record-manual-performance", ['value' => 99, 'comments' => 'Après'])->assertStatus(409);
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/evaluate")->assertStatus(409);
        $this->assertEquals(7, (float) DB::table('crm_objectives')->where('id', $o)->value('achieved_value'));
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/close")->assertStatus(409);
    }

    public function test_affectations_cannot_exceed_target(): void
    {
        $o = $this->objective($this->kpi, 'A', 10);
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/assign", ['affectations' => [['type' => 'COMMERCIAL', 'target_id' => $this->id('B'), 'value_allocated' => 50]]])->assertStatus(400);
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/assign", ['affectations' => [['type' => 'COMMERCIAL', 'target_id' => $this->id('B'), 'value_allocated' => 4]]])->assertOk();
    }

    public function test_f04_reassignment_requires_reorganize_right_on_general_update(): void
    {
        $opp = $this->validatedOpportunity();
        $body = ['title' => 'Opp', 'need_description' => 'Besoin', 'estimated_amount' => 1000];
        $this->as('LIM')->putJson("/api/v1/opportunities/{$opp}", $body + ['assigned_to' => $this->id('B')])->assertForbidden();
        $this->as('LIM')->putJson("/api/v1/opportunities/{$opp}", $body + ['assigned_to' => $this->id('A')])->assertOk();
        $this->as('DIR')->putJson("/api/v1/opportunities/{$opp}", ['title' => 'Titre seul'] + $body)->assertOk();
        $this->assertSame($this->id('A'), (int) DB::table('crm_opportunities')->where('id', $opp)->value('assigned_to'), 'Un champ absent ne désaffecte pas.');
        $this->as('DIR')->putJson("/api/v1/opportunities/{$opp}", $body + ['assigned_to' => 999999])->assertStatus(400);
    }

    public function test_f02_actions_only_for_people_who_can_open_the_file(): void
    {
        $opp = $this->validatedOpportunity();
        $plan = fn ($who) => ['actions' => [['title' => 'Relance', 'action_type' => 'relance', 'due_at_cameroon' => $this->due(), 'assigned_to' => $who]]];
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/create-action-plan", $plan($this->id('B')))->assertStatus(400);
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/create-action-plan", $plan(999999))->assertStatus(400);
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/create-action-plan", ['actions' => [['title' => 'Passée', 'action_type' => 'relance', 'due_at_cameroon' => '2020-01-01T10:00']]])->assertStatus(400);
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/create-action-plan", $plan($this->id('DIR')))->assertOk();
    }

    public function test_f03_reassignment_moves_actions_and_reminders(): void
    {
        $opp = $this->validatedOpportunity();
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/create-action-plan", ['actions' => [['title' => 'Relance', 'action_type' => 'relance', 'due_at_cameroon' => $this->due()]]])->assertOk();
        $this->as('DIR')->putJson("/api/v1/opportunities/{$opp}", ['title' => 'Opp', 'need_description' => 'Besoin', 'estimated_amount' => 1000, 'assigned_to' => $this->id('B')])->assertOk();
        $action = DB::table('crm_opportunity_actions')->where('opportunity_id', $opp)->first();
        $this->assertSame($this->id('B'), (int) $action->assigned_to);
        $this->assertSame([$this->id('B')], DB::table('followup_reminders')->where('action_id', $action->id)->where('status', 'scheduled')->distinct()->pluck('recipient_id')->map(fn ($v) => (int) $v)->all());
        $this->as('B')->getJson("/api/v1/opportunities/{$opp}")->assertOk();
    }

    public function test_unknown_references_answer_400_not_500(): void
    {
        $this->as('A')->postJson('/api/v1/opportunities', ['institution_id' => 999999, 'title' => 'x', 'need_description' => 'x', 'estimated_amount' => 1])->assertStatus(400);
        $this->as('A')->postJson('/api/v1/institutions', ['name' => 'Incohérente '.uniqid(), 'type' => 'PROSPECT', 'region_id' => $this->geo['other_region'], 'department_id' => $this->geo['department_id'], 'city_id' => $this->geo['city_id']])->assertStatus(400);
    }

    public function test_f06_follow_up_mission_uses_normal_mission_rules(): void
    {
        $opp = $this->validatedOpportunity();
        $objA = $this->objective($this->kpi, 'A');
        $objB = $this->objective($this->kpi, 'B');
        $date = date('Y-m-d', strtotime('+3 days'));
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/follow-up-mission", ['objective_id' => $objB, 'title' => 'Suivi', 'scheduled_date' => $date])->assertForbidden();
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/follow-up-mission", ['objective_id' => $objA, 'title' => 'Suivi', 'scheduled_date' => 'nope'])->assertStatus(400);
        $mission = $this->as('A')->postJson("/api/v1/opportunities/{$opp}/follow-up-mission", ['objective_id' => $objA, 'title' => 'Suivi', 'scheduled_date' => $date, 'primary_commercial_id' => $this->id('B')])->assertOk()->json('missionId');
        $row = DB::table('crm_missions')->where('id', $mission)->first();
        $this->assertSame($this->id('A'), (int) $row->primary_commercial_id);
        $this->assertSame('IN_CITY', $row->travel_scope);
        $this->assertSame(1, DB::table('crm_mission_targets')->where('mission_id', $mission)->count());
        $this->as('DIR')->postJson("/api/v1/opportunities/{$opp}/mark-as-lost", ['lost_reason' => 'Budget'])->assertOk();
        $this->as('A')->postJson("/api/v1/opportunities/{$opp}/follow-up-mission", ['objective_id' => $objA, 'title' => 'Suivi', 'scheduled_date' => $date])->assertStatus(409);
    }

    public function test_mission_status_route_cannot_bypass_business_actions(): void
    {
        $obj = $this->objective($this->kpi, 'A');
        $inst = $this->institution();
        $this->as('A')->postJson('/api/v1/missions', ['objective_id' => $obj, 'title' => 'Passé', 'scheduled_date' => date('Y-m-d', strtotime('-30 days')), 'targets' => [['institution_id' => $inst]]])->assertStatus(400);
        $this->as('A')->postJson('/api/v1/missions', ['objective_id' => $obj, 'title' => 'Hors période', 'scheduled_date' => date('Y-m-d', strtotime('+200 days')), 'targets' => [['institution_id' => $inst]]])->assertStatus(400);
        $m = $this->as('A')->postJson('/api/v1/missions', ['objective_id' => $obj, 'title' => 'M', 'scheduled_date' => date('Y-m-d', strtotime('+2 days')), 'targets' => [['institution_id' => $inst]]])->assertCreated()->json('id');
        $this->as('A')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'SUBMIT'])->assertOk();
        $this->as('DIR')->putJson("/api/v1/missions/{$m}/status", ['status' => 'IN_VALIDATION'])->assertOk();
        $this->as('DIR')->putJson("/api/v1/missions/{$m}/status", ['status' => 'VALIDATED'])->assertStatus(409);
        $this->as('DIR')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'VALIDATE_GATE1'])->assertOk();
        $this->as('A')->putJson("/api/v1/missions/{$m}/status", ['status' => 'IN_PROGRESS'])->assertStatus(409);
        $this->as('A')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'START'])->assertOk();
        $this->as('A')->putJson("/api/v1/missions/{$m}/status", ['status' => 'COMPLETED'])->assertStatus(409);
        $this->as('A')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'CANCEL'])->assertStatus(409);
        $this->as('A')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'COMPLETE'])->assertOk();
        $this->assertSame(1, DB::table('crm_reports')->where('mission_id', $m)->count());
        $this->as('A')->postJson("/api/v1/missions/{$m}/actions", ['action' => 'CANCEL'])->assertStatus(409);
    }

    public function test_f05_f09_field_users_read_own_profile_and_selection_lists(): void
    {
        $this->as('A')->getJson('/api/v1/users/'.$this->id('A'))->assertOk()->assertJsonPath('id', $this->id('A'));
        $this->as('A')->getJson('/api/v1/users/'.$this->id('B'))->assertForbidden();
        foreach (['regions', 'departments', 'cities', 'documentary-observations', 'mission-types', 'institution-types'] as $r) {
            $this->as('A')->getJson("/api/v1/referentials/{$r}")->assertOk();
        }
        $this->as('A')->postJson('/api/v1/referentials/cities', ['name' => 'X', 'department_id' => $this->geo['department_id']])->assertForbidden();
    }

    public function test_offline_mission_follows_online_rule_for_assigned_share(): void
    {
        $o = $this->objective($this->kpi, 'A', 10);
        $this->as('DIR')->postJson("/api/v1/objectives/{$o}/assign", ['affectations' => [['type' => 'COMMERCIAL', 'target_id' => $this->id('B'), 'value_allocated' => 4]]])->assertOk();
        $inst = $this->institution();
        $this->as('B')->postJson('/api/v1/sync/push', ['actions' => [['id' => (string) Str::uuid(), 'type' => 'mission', 'action' => 'create', 'payload' => [
            'client_request_id' => (string) Str::uuid(), 'objective_id' => $o, 'title' => 'Hors ligne', 'scheduled_date' => date('Y-m-d', strtotime('+2 days')), 'targets' => [['institution_id' => $inst]],
        ]]]])->assertOk()->assertJsonPath('successCount', 1);
    }

    public function test_f07_monitoring_rejects_future_period(): void
    {
        $this->as('DIR')->getJson('/api/v1/analytics/missions?end=2999-01-01')->assertStatus(400);
        // Le calcul normal (période passée) est couvert par la recette HTTP : il change le niveau d'isolation, incompatible avec DatabaseTransactions.
    }

    public function test_unknown_job_description_answers_400_not_500(): void
    {
        $body = ['username' => 'jd-'.uniqid(), 'full_name' => 'Fiche Inconnue', 'password' => 'Test-password-123!', 'role' => 'DIRECTION', 'job_description_id' => 999999];
        $this->as('DIR')->postJson('/api/v1/users', $body)->assertStatus(400)->assertJsonFragment(['error' => 'Fiche de poste introuvable. Choisissez une fiche de poste existante.']);
        $this->as('DIR')->putJson('/api/v1/users/'.$this->id('B'), ['full_name' => 'Test B', 'role' => 'COMMERCIAL', 'base_city_id' => $this->geo['city_id'], 'job_description_id' => 999999])->assertStatus(400);
        $this->as('DIR')->getJson('/api/v1/users/job-descriptions/all')->assertOk()->assertJsonFragment(['title' => DB::table('job_descriptions')->where('id', $this->u['A']['job_description_id'])->value('title')]);
    }

    public function test_partial_settings_are_completed_with_defaults(): void
    {
        DB::table('users')->where('id', $this->id('A'))->update(['settings' => json_encode(['language' => 'en', 'theme' => 'dark'])]);
        $this->as('A')->getJson('/api/v1/auth/settings')->assertOk()
            ->assertJsonPath('lang', 'en')->assertJsonPath('theme', 'dark')
            ->assertJsonPath('notifications.push', false)->assertJsonPath('sync.frequency', 15);
    }

    public function test_manager_sends_a_password_reset_link(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.username' => 'test',
            'remontada.public_urls.pwa' => 'https://pwa.test', 'remontada.public_urls.backoffice' => 'https://bo.test/']);
        $body = '';
        Mail::shouldReceive('html')->twice()->andReturnUsing(function ($html) use (&$body) {
            $body = $html;
        });
        $url = '/api/v1/users/'.$this->id('A').'/password-reset';
        $old = DB::table('users')->where('id', $this->id('A'))->value('password');

        $this->as('B')->postJson($url)->assertStatus(403);
        DB::table('job_feature_permissions')->insert(['job_description_id' => $this->u['LIM']['job_description_id'], 'module_id' => 'admin', 'feature_id' => 'users', 'can_view' => 1, 'can_view_all' => 1, 'can_update' => 0]);
        $this->as('LIM')->postJson($url)->assertStatus(403);
        $this->as('DIR')->postJson($url)->assertOk()->assertJsonPath('email', $this->u['A']['email']);
        $this->as('DIR')->postJson($url)->assertStatus(429);
        $this->assertSame($old, DB::table('users')->where('id', $this->id('A'))->value('password'));

        $this->assertStringContainsString('https://pwa.test/?passwordSetupTicket=', $body);
        $this->assertStringContainsString('Suite à votre demande', $body);
        preg_match('/passwordSetupTicket=([0-9a-f-]+)/', $body, $ticket);
        preg_match('/Code :<\/strong> (\d{6})/', $body, $otp);
        $reset = ['ticket' => $ticket[1], 'otp' => $otp[1], 'newPassword' => 'Nouveau-passe-456!'];
        // Une erreur de saisie ne doit pas faire expirer le lien.
        $this->postJson('/api/v1/auth/reset-password', ['otp' => $otp[1] === '000000' ? '111111' : '000000'] + $reset)->assertStatus(400);
        DB::statement('SET timestamp = UNIX_TIMESTAMP() + 2');
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertOk();
        DB::statement('SET timestamp = DEFAULT');
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/users/'.$this->id('LIM').'/password-reset')->assertOk();
        $this->assertStringContainsString('https://bo.test/?passwordSetupTicket=', $body);
        $this->assertTrue(password_verify('Nouveau-passe-456!', DB::table('users')->where('id', $this->id('A'))->value('password')));
    }

    public function test_password_reset_link_refusals(): void
    {
        config(['mail.default' => 'array']);
        $this->as('DIR')->postJson('/api/v1/users/'.$this->id('A').'/password-reset')->assertStatus(503);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('user_id', $this->id('A'))->count());
        DB::table('users')->where('id', $this->id('A'))->update(['email' => null]);
        $this->as('DIR')->postJson('/api/v1/users/'.$this->id('A').'/password-reset')->assertStatus(400);
        DB::table('users')->where('id', $this->id('B'))->update(['is_active' => 0]);
        $this->as('DIR')->postJson('/api/v1/users/'.$this->id('B').'/password-reset')->assertStatus(400);
        $admin = DB::table('users')->insertGetId(['username' => 'adm-'.uniqid(), 'password' => 'x', 'full_name' => 'Admin', 'email' => uniqid().'@example.test', 'role' => 'ADMIN']);
        $this->as('DIR')->postJson("/api/v1/users/{$admin}/password-reset")->assertStatus(404);
    }
}
