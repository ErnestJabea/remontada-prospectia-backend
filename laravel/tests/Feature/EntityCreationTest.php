<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Création de chaque entité par l'API, comme le backoffice et la PWA l'envoient :
 * cas valide, doublon et données manquantes. Aucune erreur 500 n'est admise.
 * (Missions, rapports, opportunités et synchronisation : WorkflowParityTest.)
 */
class EntityCreationTest extends TestCase
{
    use DatabaseTransactions;

    private array $u = [];

    private array $geo = [];

    private string $t;

    private int $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $t = strtoupper(substr(uniqid(), -6));
        $country = DB::table('crm_ref_countries')->insertGetId(['code' => "T{$t}", 'name' => "Pays {$t}"]);
        $region = DB::table('crm_ref_regions')->insertGetId(['code' => "R{$t}", 'name' => "Région {$t}", 'country_id' => $country]);
        $department = DB::table('crm_ref_departments')->insertGetId(['code' => "D{$t}", 'name' => "Département {$t}", 'region_id' => $region]);
        $city = DB::table('crm_ref_cities')->insertGetId(['name' => "Ville {$t}", 'department_id' => $department]);
        $this->geo = ['region_id' => $region, 'department_id' => $department, 'city_id' => $city];
        $this->job = DB::table('job_descriptions')->insertGetId(['title' => "Commercial {$t}", 'role_category' => 'COMMERCIAL']);
        foreach (['objectives', 'institutions'] as $f) {
            DB::table('job_feature_permissions')->insert(['job_description_id' => $this->job, 'module_id' => 'crm', 'feature_id' => $f, 'can_view' => 1, 'can_create' => 1, 'can_update' => 1]);
        }
        $hash = password_hash('Test-password-123!', PASSWORD_BCRYPT, ['cost' => 4]);
        foreach (['A' => ['COMMERCIAL', $this->job, $city], 'B' => ['COMMERCIAL', $this->job, $city], 'DIR' => ['DIRECTION', null, null]] as $k => [$role, $jd, $base]) {
            $id = DB::table('users')->insertGetId([
                'username' => strtolower("c-{$k}-{$t}"), 'password' => $hash, 'full_name' => "Test {$k} {$t}", 'email' => strtolower("c-{$k}-{$t}@example.test"),
                'role' => $role, 'is_active' => 1, 'is_verified' => 1, 'job_description_id' => $jd, 'base_city_id' => $base,
            ]);
            $this->u[$k] = (array) DB::selectOne('SELECT * FROM users WHERE id=?', [$id]);
        }
    }

    private function as(string $k): static
    {
        $token = app(JwtService::class)->createAccessToken($this->u[$k], 'mobile_pwa');

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    private function mailer(): object
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.username' => 'test',
            'remontada.public_urls.pwa' => 'https://pwa.test', 'remontada.public_urls.backoffice' => 'https://bo.test']);
        $sent = new \ArrayObject;
        Mail::shouldReceive('html')->andReturnUsing(function ($html) use ($sent) {
            $sent[] = $html;
        });

        return $sent;
    }

    public function test_users_are_created_by_the_direction(): void
    {
        $sent = $this->mailer();
        $commercial = ['username' => "new-com-{$this->t}", 'full_name' => 'Nouveau Commercial', 'email' => "new-com-{$this->t}@example.test",
            'password' => 'Mot-de-passe-123!', 'role' => 'COMMERCIAL', 'job_description_id' => $this->job, 'base_city_id' => $this->geo['city_id']];

        $this->as('A')->postJson('/api/v1/users', $commercial)->assertForbidden();
        $id = $this->as('DIR')->postJson('/api/v1/users', $commercial)->assertCreated()->json('id');
        $this->assertSame('COMMERCIAL', DB::table('users')->where('id', $id)->value('role'));
        $this->assertCount(1, $sent, "Le commercial reçoit l'invitation.");
        $this->assertStringContainsString('https://pwa.test/?passwordSetupTicket=', $sent[0]);
        $this->assertFalse(password_verify('Mot-de-passe-123!', DB::table('users')->where('id', $id)->value('password')), "Le mot de passe saisi n'est pas utilisé.");

        $direction = ['username' => "new-dir-{$this->t}", 'full_name' => 'Nouvelle Direction', 'email' => "new-dir-{$this->t}@example.test", 'password' => 'Mot-de-passe-123!', 'role' => 'DIRECTION'];
        $dir = $this->as('DIR')->postJson('/api/v1/users', $direction)->assertCreated()->json('id');
        $this->assertTrue(password_verify('Mot-de-passe-123!', DB::table('users')->where('id', $dir)->value('password')));
        $this->assertCount(1, $sent, "La direction choisit son mot de passe : pas d'invitation.");

        $this->as('DIR')->postJson('/api/v1/users', $commercial)->assertStatus(409);
        $this->as('DIR')->postJson('/api/v1/users', ['base_city_id' => null, 'username' => "x-{$this->t}"] + $commercial)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/users', ['password' => 'faible', 'username' => "y-{$this->t}"] + $direction)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/users', ['job_description_id' => 999999, 'username' => "z-{$this->t}"] + $direction)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/users', ['role' => 'ADMIN', 'username' => "w-{$this->t}"] + $direction)->assertStatus(400);
    }

    public function test_every_referential_can_be_created(): void
    {
        $t = $this->t;
        $country = $this->as('DIR')->postJson('/api/v1/referentials/countries', ['code' => "C{$t}", 'name' => "Pays neuf {$t}"])->assertCreated()->json('id');
        $region = $this->as('DIR')->postJson('/api/v1/referentials/regions', ['code' => "G{$t}", 'name' => "Région neuve {$t}", 'country_id' => $country])->assertCreated()->json('id');
        $department = $this->as('DIR')->postJson('/api/v1/referentials/departments', ['code' => "E{$t}", 'name' => "Département neuf {$t}", 'region_id' => $region])->assertCreated()->json('id');
        $this->as('DIR')->postJson('/api/v1/referentials/cities', ['name' => "Ville neuve {$t}", 'department_id' => $department])->assertCreated();
        foreach (['institution-types', 'influence-levels', 'priorities', 'mission-types', 'period-types', 'documentary-observations'] as $i => $resource) {
            $this->as('DIR')->postJson("/api/v1/referentials/{$resource}", ['code' => "X{$i}{$t}", 'name' => "Libellé {$i} {$t}", 'name_en' => "Label {$i}"])->assertCreated();
            $this->as('DIR')->postJson("/api/v1/referentials/{$resource}", ['code' => "X{$i}{$t}", 'name' => 'Doublon'])->assertStatus(400);
            $this->as('DIR')->postJson("/api/v1/referentials/{$resource}", ['name' => 'Sans code'])->assertStatus(400);
            $this->as('DIR')->getJson("/api/v1/referentials/{$resource}")->assertOk()->assertJsonFragment(['code' => "X{$i}{$t}"]);
        }
        $this->as('DIR')->postJson('/api/v1/referentials/departments', ['code' => "F{$t}", 'name' => 'Sans région'])->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/referentials/cities', ['name' => 'Ville orpheline', 'department_id' => 999999])->assertStatus(400);
        $this->as('A')->postJson('/api/v1/referentials/priorities', ['code' => "P{$t}", 'name' => 'Refusé'])->assertForbidden();
    }

    public function test_objective_domains_and_kpis_can_be_created(): void
    {
        $t = $this->t;
        $domain = $this->as('DIR')->postJson('/api/v1/objectives/domains', ['code' => "dom{$t}", 'name' => "Domaine {$t}"])->assertCreated()->json('id');
        $this->assertSame("DOM{$t}", DB::table('objectif_domaines')->where('id', $domain)->value('code'));
        $this->as('DIR')->postJson('/api/v1/objectives/domains', ['code' => "DOM{$t}", 'name' => 'Doublon'])->assertStatus(409);
        $this->as('DIR')->postJson('/api/v1/objectives/domains', ['name' => 'Sans code'])->assertStatus(400);

        $kpi = ['code' => "kpi{$t}", 'name' => "KPI {$t}", 'domain_id' => $domain, 'type' => 'QUANTITATIVE', 'unit' => 'u', 'calculation_source' => 'MISSIONS'];
        $this->as('DIR')->postJson('/api/v1/objectives/kpis', $kpi)->assertCreated();
        $this->as('DIR')->postJson('/api/v1/objectives/kpis', $kpi)->assertStatus(409);
        $this->as('DIR')->postJson('/api/v1/objectives/kpis', ['code' => "Q{$t}", 'domain_id' => 999999] + $kpi)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/objectives/kpis', ['code' => "R{$t}", 'type' => 'QUALITATIVE'] + $kpi)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/objectives/kpis', ['code' => "S{$t}", 'calculation_rule' => '{oops'] + $kpi)->assertStatus(400);
    }

    public function test_a_commercial_adds_the_missing_domain_and_kpi_while_importing_his_sheet(): void
    {
        $t = $this->t;
        $domain = $this->as('A')->postJson('/api/v1/objectives/domains', ['code' => "imp{$t}", 'name' => "Coordination {$t}"])
            ->assertCreated()->assertJsonPath('domain.code', "IMP{$t}")->json('id');
        $kpi = $this->as('A')->postJson('/api/v1/objectives/kpis', ['code' => "ik{$t}", 'name' => "Réunions {$t}", 'domain_id' => $domain, 'type' => 'QUALITATIVE', 'unit' => 'appréciation', 'calculation_source' => 'MANUAL'])
            ->assertCreated()->assertJsonPath('kpi.domain_name', "Coordination {$t}")->json('id');
        $this->assertSame(2, DB::table('crm_notifications')->where('user_id', $this->u['DIR']['id'])->where('type', 'OBJECTIVE_CATALOG_ADDED')->count(), 'La Direction est prévenue de chaque ajout.');

        // Il ajoute, il n'administre pas : ni modification ni suppression.
        $this->as('A')->putJson("/api/v1/objectives/domains/{$domain}", ['code' => "IMP{$t}", 'name' => 'Renommé'])->assertForbidden();
        $this->as('A')->deleteJson("/api/v1/objectives/kpis/{$kpi}")->assertForbidden();
        $this->as('A')->postJson('/api/v1/objectives/domains', ['code' => "IMP{$t}", 'name' => 'Doublon'])->assertStatus(409);

        $request = '1a2b3c4d-5e6f-4a1b-8c2d-'.strtolower(str_pad($t, 12, '0'));
        $this->as('A')->postJson('/api/v1/objectives/proposals', ['title' => 'Coordonner', 'description' => 'Niveau : régulier', 'period_type' => 'SEMESTER',
            'start_date' => '2026-07-01', 'end_date' => '2026-12-31', 'domain_id' => $domain, 'kpi_id' => $kpi, 'target_qlty' => 'Régulier', 'qualitative_criteria' => ['Régulier'], 'client_request_id' => $request])->assertCreated();

        // Sans le droit « Objectifs : créer » sur sa fiche de poste, rien n'est ajouté.
        DB::table('job_feature_permissions')->where('job_description_id', $this->job)->where('feature_id', 'objectives')->update(['can_create' => 0]);
        $this->as('B')->postJson('/api/v1/objectives/domains', ['code' => "NO{$t}", 'name' => 'Refusé'])
            ->assertForbidden()->assertJsonPath('error', 'Cette action n’est pas autorisée par votre fiche de poste.');
        $this->assertFalse(DB::table('objectif_domaines')->where('code', "NO{$t}")->exists());
    }

    public function test_objectives_are_created_by_the_direction_and_proposed_from_the_field(): void
    {
        $domain = DB::table('objectif_domaines')->insertGetId(['code' => "OD{$this->t}", 'name' => "Domaine {$this->t}"]);
        $kpi = DB::table('kpis')->insertGetId(['code' => "OK{$this->t}", 'name' => "KPI {$this->t}", 'domain_id' => $domain, 'type' => 'QUANTITATIVE', 'unit' => 'u', 'calculation_source' => 'MANUAL']);
        $base = ['title' => 'Objectif', 'description' => 'Description', 'period_type' => 'MONTHLY', 'start_date' => date('Y-m-01'), 'end_date' => date('Y-m-t'),
            'domain_id' => $domain, 'kpi_id' => $kpi, 'target_value' => 12];

        $this->as('DIR')->postJson('/api/v1/objectives', $base + ['responsible_id' => $this->u['A']['id']])->assertCreated();
        $this->as('DIR')->postJson('/api/v1/objectives', ['kpi_id' => 999999] + $base)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/objectives', ['start_date' => date('Y-m-t'), 'end_date' => date('Y-m-01')] + $base)->assertStatus(400);

        $request = '0f8b7c1e-6a4d-4c1b-9e2f-'.strtolower(str_pad($this->t, 12, '0'));
        $proposal = $this->as('A')->postJson('/api/v1/objectives/proposals', $base + ['client_request_id' => $request, 'submit_immediately' => true])->assertCreated();
        $this->assertSame('SUBMITTED', DB::table('crm_objectives')->where('id', $proposal->json('objective.id'))->value('status'));
        $this->as('A')->postJson('/api/v1/objectives/proposals', $base + ['client_request_id' => $request])->assertOk()->assertJsonPath('created', false);
        $this->as('B')->postJson('/api/v1/objectives/proposals', $base + ['client_request_id' => $request])->assertStatus(409);
        $this->as('A')->postJson('/api/v1/objectives/proposals', ['description' => ''] + $base)->assertStatus(400);
        $this->as('DIR')->postJson('/api/v1/objectives/proposals', $base)->assertForbidden();
    }

    public function test_institutions_and_contacts_are_created(): void
    {
        $institution = ['name' => "Ministère {$this->t}", 'type' => 'PROSPECT', 'phone' => '+237 600 00 00 00', 'email' => 'contact@example.test'] + $this->geo;
        $id = $this->as('A')->postJson('/api/v1/institutions', $institution)->assertCreated()->json('id');
        $this->assertSame((int) $this->u['A']['id'], (int) DB::table('crm_institutions')->where('id', $id)->value('created_by'));
        $this->assertTrue(DB::table('crm_notifications')->where('type', 'PROSPECT_CREATED')->where('target_id', $id)->exists(), 'La direction est prévenue.');
        $this->as('DIR')->postJson('/api/v1/institutions', ['name' => "Administration {$this->t}", 'type' => 'ADMINISTRATION'] + $this->geo)->assertCreated();
        $this->as('A')->postJson('/api/v1/institutions', ['type' => 'AUTRE'] + $institution)->assertStatus(400);
        $this->as('A')->postJson('/api/v1/institutions', ['name' => ''] + $institution)->assertStatus(400);
        $this->as('A')->postJson('/api/v1/institutions', ['city_id' => 999999] + $institution)->assertStatus(400);

        $contact = ['first_name' => 'Awa', 'last_name' => 'Ngono', 'job_title' => 'Directrice', 'influence_level' => 'DECIDEUR', 'email' => 'awa@example.test'];
        $this->as('A')->postJson("/api/v1/institutions/{$id}/contacts", $contact)->assertCreated();
        $this->as('A')->postJson("/api/v1/institutions/{$id}/contacts", ['influence_level' => 'INCONNU'] + $contact)->assertStatus(400);
        $this->as('A')->postJson("/api/v1/institutions/{$id}/contacts", ['job_title' => ''] + $contact)->assertStatus(400);
        $this->assertSame(1, DB::table('crm_contacts')->where('institution_id', $id)->count());
    }
}
