<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Données de démonstration réalistes (recette, démonstrations, tests visuels).
 *
 *   DB_DATABASE=remontada_demo php artisan db:seed --class=DemoDataSeeder
 *
 * Refuse de s'exécuter si le nom de la base ne contient pas « demo » :
 * ne peut jamais toucher la production ni la base de développement.
 */
class DemoDataSeeder extends Seeder
{
    private const INSTITUTIONS = [
        ['Ministère des Finances (MINFI)', 'ADMINISTRATION', 'Yaoundé'],
        ['Ministère de l’Éducation de Base (MINEDUB)', 'ADMINISTRATION', 'Yaoundé'],
        ['Ministère de la Santé Publique (MINSANTE)', 'ADMINISTRATION', 'Yaoundé'],
        ['Ministère de l’Administration Territoriale (MINAT)', 'ADMINISTRATION', 'Yaoundé'],
        ['Office du Baccalauréat du Cameroun', 'ADMINISTRATION', 'Yaoundé'],
        ['Direction Générale des Impôts', 'ADMINISTRATION', 'Yaoundé'],
        ['Délégation régionale MINESEC du Littoral', 'ADMINISTRATION', 'Douala'],
        ['Communauté Urbaine de Douala', 'CTD', 'Douala'],
        ['Commune d’arrondissement de Yaoundé 3e', 'CTD', 'Yaoundé'],
        ['Commune de Bafoussam 1er', 'CTD', 'Bafoussam'],
        ['Commune urbaine de Garoua', 'CTD', 'Garoua'],
        ['Commune de Bamenda II', 'CTD', 'Bamenda'],
        ['Région de l’Ouest — Conseil régional', 'CTD', 'Bafoussam'],
        ['Caisse Nationale de Prévoyance Sociale (CNPS)', 'ENTERPRISE_PUBLIQUE', 'Yaoundé'],
        ['CAMTEL', 'ENTERPRISE_PUBLIQUE', 'Yaoundé'],
        ['Port Autonome de Douala', 'ENTERPRISE_PUBLIQUE', 'Douala'],
        ['CAMWATER', 'ENTERPRISE_PUBLIQUE', 'Douala'],
        ['SONARA', 'ENTERPRISE_PUBLIQUE', 'Limbé'],
        ['Université de Yaoundé I', 'ENTERPRISE_PUBLIQUE', 'Yaoundé'],
        ['Hôpital Régional de Ngaoundéré', 'ENTERPRISE_PUBLIQUE', 'Ngaoundéré'],
        ['Groupe scolaire Les Lauréats', 'PROSPECT', 'Douala'],
        ['Clinique de l’Espoir', 'PROSPECT', 'Bertoua'],
        ['Coopérative agricole du Moungo', 'PROSPECT', 'Nkongsamba'],
        ['Institut supérieur de commerce d’Ebolowa', 'PROSPECT', 'Ebolowa'],
    ];

    private const NEEDS = [
        ['Registres d’état civil 2027', 'Renouvellement des registres de naissance, mariage et décès pour les centres d’état civil.', 18_500_000],
        ['Diplômes sécurisés du baccalauréat', 'Impression de diplômes avec hologramme et numérotation unique.', 96_000_000],
        ['Bulletins et cartes scolaires', 'Cartes d’identité scolaires et bulletins pré-imprimés pour la rentrée.', 12_400_000],
        ['Quittanciers et timbres fiscaux', 'Carnets de quittances numérotés et timbres sécurisés.', 64_000_000],
        ['Carnets de santé mère-enfant', 'Carnets de suivi pour les districts de santé de la région.', 27_800_000],
        ['Cartes d’assuré social', 'Cartes plastifiées avec QR code pour les assurés.', 41_500_000],
        ['Imprimés administratifs standard', 'Chemises, sous-chemises, papier à en-tête et formulaires.', 6_900_000],
        ['Rapport annuel et brochures', 'Mise en page et impression du rapport annuel et de plaquettes.', 9_300_000],
        ['Tickets de stationnement sécurisés', 'Carnets de tickets numérotés pour la police municipale.', 15_200_000],
        ['Factures pré-imprimées', 'Liasses de factures autocopiantes numérotées.', 22_000_000],
        ['Attestations de réussite', 'Attestations sécurisées pour les examens officiels.', 33_600_000],
        ['Calendriers et agendas institutionnels', 'Commande de fin d’année pour les services centraux.', 4_800_000],
    ];

    public function run(): void
    {
        $db = DB::getDatabaseName();
        if (! str_contains(strtolower($db), 'demo')) {
            throw new RuntimeException("Refus : la base « {$db} » n'est pas une base de démonstration.");
        }
        mt_srand(2026);
        $now = time();
        $at = fn (int $daysAgo, int $hour = 9) => date('Y-m-d H:i:s', $now - $daysAgo * 86400 - mt_rand(0, 6) * 3600 + ($hour - 9) * 3600);
        $pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['crm_report_opportunities', 'crm_report_histories', 'crm_report_comments', 'crm_reports', 'crm_opportunity_stage_histories', 'crm_opportunity_actions',
            'crm_opportunity_comments', 'crm_opportunity_mission_links', 'crm_opportunities', 'crm_mission_target_opportunities', 'crm_mission_targets', 'crm_mission_associates',
            'crm_missions', 'objectif_affectations', 'objectif_historiques', 'objectif_resultats', 'objectif_moyens', 'objectif_formations', 'crm_objectives', 'crm_contacts',
            'crm_institutions', 'crm_notifications', 'notification_deliveries', 'followup_reminders', 'crm_login_history', 'crm_audit_logs'] as $t) {
            DB::table($t)->truncate();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        // Géographie réelle de la base
        $cities = [];
        foreach (DB::select('SELECT c.id, c.name, c.department_id, d.region_id FROM crm_ref_cities c JOIN crm_ref_departments d ON d.id = c.department_id') as $c) {
            $cities[mb_strtolower($c->name)] ??= $c;
        }
        $city = function (string $name) use ($cities) {
            foreach ($cities as $key => $c) {
                if (str_starts_with($key, mb_strtolower($name))) {
                    return $c;
                }
            }

            return reset($cities);
        };

        $direction = DB::table('users')->where('role', 'DIRECTION')->where('is_active', 1)->value('id');
        $commercials = DB::table('users')->where('role', 'COMMERCIAL')->where('is_active', 1)->orderBy('id')->pluck('id')->all();
        $bases = ['Yaoundé', 'Douala', 'Yaoundé', 'Bafoussam', 'Douala', 'Garoua'];
        foreach ($commercials as $i => $id) {
            DB::table('users')->where('id', $id)->update(['base_city_id' => $city($bases[$i % count($bases)])->id]);
        }

        // Institutions
        $institutions = [];
        foreach (self::INSTITUTIONS as $i => [$name, $type, $town]) {
            $c = $city($town);
            $institutions[] = ['id' => DB::table('crm_institutions')->insertGetId([
                'name' => $name, 'type' => $type, 'region_id' => $c->region_id, 'department_id' => $c->department_id, 'city_id' => $c->id,
                'phone' => $i % 4 === 3 ? null : '+237 6'.mt_rand(50, 99).' '.mt_rand(10, 99).' '.mt_rand(10, 99).' '.mt_rand(10, 99),
                'email' => $i % 3 === 2 ? null : 'contact'.($i + 1).'@exemple.cm', 'is_active' => 1,
                'created_by' => $type === 'PROSPECT' ? $pick($commercials) : $direction, 'created_at' => $at(mt_rand(20, 160)),
            ]), 'city' => $c];
        }

        // Objectifs
        $kpis = DB::table('kpis')->where('active', 1)->where('type', '<>', 'QUALITATIVE')->get();
        $objectives = [];
        $objStatuses = ['IN_PROGRESS', 'IN_PROGRESS', 'ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'VALIDATED', 'IN_PROGRESS', 'CLOSED', 'DRAFT', 'IN_PROGRESS', 'ASSIGNED', 'IN_PROGRESS'];
        foreach ($objStatuses as $i => $status) {
            $kpi = $kpis[$i % count($kpis)];
            $target = $kpi->type === 'FINANCIAL' ? 150_000_000 : [20, 30, 12, 40][$i % 4];
            $achieved = round($target * mt_rand(25, 115) / 100, 0);
            $responsible = $commercials[$i % count($commercials)];
            $objectives[] = DB::table('crm_objectives')->insertGetId([
                'code' => sprintf('OBJ-2026-%03d', $i + 1), 'title' => [
                    'Visites des administrations centrales', 'Détection d’opportunités dans les CTD', 'Contrats signés avec les entreprises publiques', 'Chiffre d’affaires imprimés sécurisés',
                ][$i % 4].' — '.['T4', 'S2', 'Novembre', 'Décembre'][$i % 4],
                'period_type' => ['TRIMESTER', 'SEMESTER', 'MONTHLY', 'MONTHLY'][$i % 4], 'start_date' => date('Y-m-d', $now - mt_rand(40, 90) * 86400),
                'end_date' => date('Y-m-d', $now + ($i === 2 || $i === 6 ? -mt_rand(3, 15) : mt_rand(10, 80)) * 86400), 'responsible_id' => $responsible,
                'domain_id' => $kpi->domain_id, 'kpi_id' => $kpi->id, 'objective_nature' => 'QUANTITATIVE', 'target_value' => $target, 'unit' => $kpi->unit ?? '',
                'min_level' => $target * 0.8, 'expected_level' => $target, 'excellent_level' => $target * 1.2, 'achieved_value' => $status === 'DRAFT' ? 0 : $achieved,
                'achievement_rate' => $status === 'DRAFT' ? 0 : round($achieved / $target * 100, 2), 'qualitative_criteria' => '[]', 'status' => $status, 'created_by' => $direction,
                'created_at' => $at(mt_rand(30, 110)),
            ]);
        }

        // Missions
        $missionStatuses = array_merge(array_fill(0, 9, 'CLOSED'), array_fill(0, 6, 'COMPLETED'), array_fill(0, 7, 'PLANNED'), array_fill(0, 4, 'IN_PROGRESS'),
            array_fill(0, 5, 'SUBMITTED'), array_fill(0, 3, 'DRAFT'), ['REJECTED', 'CANCELLED', 'POSTPONED', 'POSTPONED']);
        $missions = [];
        foreach ($missionStatuses as $i => $status) {
            $inst = $institutions[$i % count($institutions)];
            $commercial = $commercials[$i % count($commercials)];
            $base = DB::table('users')->where('id', $commercial)->value('base_city_id');
            $out = $inst['city']->id !== $base;
            $created = mt_rand(2, 85);
            $scheduledOffset = match ($status) {
                'CLOSED', 'COMPLETED' => -mt_rand(3, max(4, $created - 1)),
                'PLANNED' => $i % 3 === 0 ? -mt_rand(2, 9) : mt_rand(2, 25),
                'IN_PROGRESS' => 0,
                default => mt_rand(5, 30),
            };
            $id = DB::table('crm_missions')->insertGetId([
                'objective_id' => $objectives[$i % count($objectives)], 'institution_id' => $inst['id'], 'title' => 'Visite — '.self::INSTITUTIONS[$i % count(self::INSTITUTIONS)][0],
                'scheduled_date' => date('Y-m-d H:i:s', $now + $scheduledOffset * 86400), 'duration_hours' => [2, 3, 4, 8][$i % 4], 'primary_commercial_id' => $commercial,
                'region_id' => $inst['city']->region_id, 'department_id' => $inst['city']->department_id, 'city_id' => $inst['city']->id, 'base_city_id' => $base,
                'travel_scope' => $out ? 'OUT_OF_CITY' : 'IN_CITY', 'transport_mode' => $out ? 'SERVICE_VEHICLE' : null,
                'estimated_travel_cost' => $out ? mt_rand(35, 180) * 1000 : 0, 'mission_reference' => sprintf('MIS-2026-%05d', $i + 1),
                'mission_type' => 'PROSPECTION', 'strategic_objective' => $pick(['IDENTIFIER_BESOIN', 'OBTENIR_RDV', 'QUALIFIER_OPPORTUNITE', 'PREPARER_OFFRE']),
                'status' => $status, 'gate1_validated_at' => in_array($status, ['PLANNED', 'IN_PROGRESS', 'COMPLETED', 'CLOSED', 'POSTPONED']) ? $at($created - 1) : null,
                'gate1_validated_by' => in_array($status, ['PLANNED', 'IN_PROGRESS', 'COMPLETED', 'CLOSED', 'POSTPONED']) ? $direction : null,
                'completed_at' => in_array($status, ['COMPLETED', 'CLOSED']) ? date('Y-m-d H:i:s', $now + $scheduledOffset * 86400 + 4 * 3600) : null,
                'created_at' => $at($created),
            ]);
            DB::table('crm_mission_targets')->insert(['mission_id' => $id, 'institution_id' => $inst['id'], 'visit_order' => 1, 'priority' => $pick(['LOW', 'MEDIUM', 'HIGH'])]);
            $missions[] = ['id' => $id, 'status' => $status, 'commercial' => $commercial, 'institution' => $inst['id'], 'objective' => $objectives[$i % count($objectives)], 'created' => $created];
        }

        // Opportunités
        $oppStatuses = ['DETECTED', 'DETECTED', 'DETECTED', 'SUBMITTED', 'SUBMITTED', 'SUBMITTED', 'TO_CORRECT', 'VALIDATED', 'VALIDATED', 'IN_ANALYSIS', 'IN_ANALYSIS',
            'ACTION_PLAN', 'ACTION_PLAN', 'ACTION_PLAN', 'PROPOSAL', 'PROPOSAL', 'PROPOSAL', 'NEGOTIATION', 'NEGOTIATION', 'DECISION', 'WON', 'WON', 'WON', 'WON', 'LOST', 'LOST', 'REJECTED'];
        $stages = ['DETECTED' => 'DETECTION', 'SUBMITTED' => 'QUALIFICATION', 'TO_CORRECT' => 'DETECTION', 'VALIDATED' => 'QUALIFICATION', 'IN_ANALYSIS' => 'ANALYSE',
            'ACTION_PLAN' => 'ANALYSE', 'PROPOSAL' => 'PROPOSITION', 'NEGOTIATION' => 'NEGOCIATION', 'DECISION' => 'DECISION', 'WON' => 'SIGNATURE', 'LOST' => 'DECISION', 'REJECTED' => 'QUALIFICATION'];
        $opportunities = [];
        foreach ($oppStatuses as $i => $status) {
            [$title, $need, $amount] = self::NEEDS[$i % count(self::NEEDS)];
            $amount = (int) round($amount * mt_rand(70, 140) / 100, -5);
            $created = mt_rand(3, 110);
            $stale = $i % 5 === 1 && ! in_array($status, ['WON', 'LOST', 'REJECTED']);
            $inst = $institutions[($i * 7) % count($institutions)];
            $id = DB::table('crm_opportunities')->insertGetId([
                'code' => sprintf('OP-%05d', $i + 1), 'institution_id' => $inst['id'], 'title' => $title, 'need_description' => $need,
                'estimated_amount' => $amount, 'final_amount' => $status === 'WON' ? (int) round($amount * mt_rand(85, 105) / 100, -5) : null,
                'priority' => $pick(['LOW', 'MEDIUM', 'MEDIUM', 'HIGH']), 'status' => $status, 'pipeline_stage' => $stages[$status],
                'assigned_to' => $commercials[$i % count($commercials)], 'lost_reason' => $status === 'LOST' ? 'Budget reporté à l’exercice suivant.' : null,
                'validated_by' => in_array($status, ['DETECTED', 'SUBMITTED', 'TO_CORRECT']) ? null : $direction,
                'decision_date' => in_array($status, ['WON', 'LOST']) ? $at(mt_rand(1, max(2, $created - 2))) : null,
                'created_at' => $at($created), 'updated_at' => $stale ? $at(max($created, 35)) : $at(mt_rand(0, min(20, $created))),
            ]);
            DB::table('crm_opportunity_stage_histories')->insert(['opportunity_id' => $id, 'old_status' => null, 'new_status' => 'DETECTED', 'action' => 'Créer opportunité', 'performed_by' => $commercials[$i % count($commercials)], 'performed_at' => $at($created)]);
            $opportunities[] = $id;
        }

        // Rapports des missions terminées
        $reportStatuses = ['VALIDE', 'VALIDE', 'VALIDE', 'VALIDE', 'VALIDE', 'SOUMIS', 'SOUMIS', 'SOUMIS', 'SOUMIS', 'A_COMPLETER', 'A_COMPLETER', 'CORRECTION_DEMANDEE', 'BROUILLON_AUTO', 'VALIDE', 'REJETE'];
        $done = array_values(array_filter($missions, fn ($m) => in_array($m['status'], ['COMPLETED', 'CLOSED'])));
        foreach ($done as $i => $m) {
            $status = $reportStatuses[$i % count($reportStatuses)];
            $submitted = in_array($status, ['SOUMIS', 'VALIDE', 'REJETE', 'CORRECTION_DEMANDEE']) ? $at(max(1, $m['created'] - 3)) : null;
            $id = DB::table('crm_reports')->insertGetId([
                'code' => sprintf('RAP-2026-%04d', $i + 1), 'report_type' => 'mission_report', 'mission_id' => $m['id'], 'objective_id' => $m['objective'], 'institution_id' => $m['institution'],
                'commercial_id' => $m['commercial'], 'status' => $status, 'generated_from' => 'system', 'generated_by' => $m['commercial'],
                'executive_summary' => $status === 'BROUILLON_AUTO' ? '' : 'Rencontre avec la direction administrative ; besoin confirmé pour l’exercice 2027.',
                'results' => $status === 'BROUILLON_AUTO' ? '' : 'Cahier des charges attendu sous quinze jours ; interlocuteur identifié.',
                'submitted_by' => $submitted ? $m['commercial'] : null, 'submitted_at' => $submitted,
                'validated_by' => $status === 'VALIDE' ? $direction : null, 'validated_at' => $status === 'VALIDE' ? date('Y-m-d H:i:s', strtotime($submitted) + mt_rand(6, 96) * 3600) : null,
                'rejection_reason' => $status === 'REJETE' ? 'Compte rendu trop sommaire.' : null,
                'created_at' => $at(max(1, $m['created'] - 2)),
            ]);
            if ($i < count($opportunities)) {
                DB::table('crm_report_opportunities')->insert(['activity_report_id' => $id, 'opportunity_id' => $opportunities[$i], 'relation_type' => 'PRIMARY']);
            }
        }

        // Historique de connexion (module sécurité)
        $users = DB::table('users')->where('is_active', 1)->get(['id', 'username', 'role']);
        for ($d = 0; $d < 30; $d++) {
            foreach ($users as $u) {
                if (mt_rand(0, 3) === 0) {
                    continue;
                }
                DB::table('crm_login_history')->insert(['user_id' => $u->id, 'username' => $u->username, 'ip_address' => '10.0.0.'.mt_rand(2, 250),
                    'client_type' => $u->role === 'COMMERCIAL' ? 'mobile_pwa' : 'web_portal', 'status' => mt_rand(0, 12) === 0 ? 'FAILED' : 'SUCCESS',
                    'failure_reason' => null, 'created_at' => $at($d, mt_rand(7, 18))]);
            }
        }
    }
}
