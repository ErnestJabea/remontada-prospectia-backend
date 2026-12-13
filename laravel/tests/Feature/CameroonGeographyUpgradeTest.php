<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Le script des communes du Cameroun complète la base sans doublon et peut être rejoué. */
class CameroonGeographyUpgradeTest extends TestCase
{
    use DatabaseTransactions;

    private function run_upgrade(): void
    {
        DB::unprepared(file_get_contents(database_path('schema/upgrades/2026-12-villes-du-cameroun.sql')));
    }

    private function counts(): array
    {
        $row = DB::selectOne("SELECT COUNT(DISTINCT r.id) regions, COUNT(DISTINCT d.id) departments, COUNT(c.id) cities
            FROM crm_ref_regions r JOIN crm_ref_departments d ON d.region_id = r.id LEFT JOIN crm_ref_cities c ON c.department_id = d.id
            WHERE r.name IN ('Adamaoua','Centre','Est','Extrême-Nord','Littoral','Nord','Nord-Ouest','Ouest','Sud','Sud-Ouest')");

        return [(int) $row->regions, (int) $row->departments, (int) $row->cities];
    }

    public function test_all_cameroon_cities_are_added_once(): void
    {
        // Données déjà présentes, écrites autrement : elles doivent être reprises, pas dupliquées.
        $country = DB::table('crm_ref_countries')->where('code', 'CMR')->value('id')
            ?? DB::table('crm_ref_countries')->insertGetId(['code' => 'CMR', 'name' => 'Cameroun']);
        $centre = DB::table('crm_ref_regions')->where('name', 'Centre')->value('id')
            ?? DB::table('crm_ref_regions')->insertGetId(['code' => 'CE', 'name' => 'Centre', 'name_en' => 'Center', 'country_id' => $country]);
        $mefou = DB::table('crm_ref_departments')->where('region_id', $centre)->where('name', 'Mefou-et-Afamba')->value('id')
            ?? DB::table('crm_ref_departments')->insertGetId(['region_id' => $centre, 'code' => 'MEFOU', 'name' => 'Mefou-et-Afamba']);
        DB::table('crm_ref_cities')->insert(['department_id' => $mefou, 'name' => 'MFOU']);

        $this->run_upgrade();
        [$regions, $departments, $cities] = $this->counts();
        $this->assertSame(10, $regions);
        $this->assertSame(58, $departments);
        $this->assertGreaterThanOrEqual(376, $cities);
        $this->assertSame(1, DB::table('crm_ref_cities')->where('department_id', $mefou)->where('name', 'Mfou')->count(), 'Ville existante reprise.');
        $this->assertSame(0, DB::table('crm_ref_departments')->where('region_id', $centre)->where('name', 'Méfou-et-Afamba')->where('id', '<>', $mefou)->count());

        $douala = DB::selectOne("SELECT c.id FROM crm_ref_cities c JOIN crm_ref_departments d ON d.id = c.department_id JOIN crm_ref_regions r ON r.id = d.region_id
            WHERE c.name = 'Douala' AND d.name = 'Wouri' AND r.name = 'Littoral'");
        $this->assertNotNull($douala, 'Ville rattachée à son département et à sa région.');
        $this->assertSame(1, DB::table('crm_ref_cities')->where('name', 'Ébolowa I')->orWhere('name', 'Ebolowa I')->count());

        $this->run_upgrade();
        $this->assertSame([$regions, $departments, $cities], $this->counts(), 'Rejouer le script ne change rien.');
    }
}
