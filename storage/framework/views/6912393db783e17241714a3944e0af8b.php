<?php $__env->startSection('title', 'Ordre de mission '.$m['mission_reference']); ?>
<?php $__env->startSection('subtitle', 'ORDRE DE MISSION AUTHENTIFIE'); ?>
<?php
    $roles = ['DECIDEUR_PRINCIPAL' => 'Decideur principal', 'PRESCRIPTEUR_TECHNIQUE' => 'Prescripteur technique', 'INFLUENCEUR' => 'Influenceur', 'AUTRE' => 'Autre contact'];
    $strategic = ['OBTENIR_RDV' => 'Obtenir un rendez-vous', 'IDENTIFIER_BESOIN' => 'Identifier un besoin', 'QUALIFIER_OPPORTUNITE' => 'Qualifier une opportunite', 'PREPARER_OFFRE' => 'Preparer une offre', 'CARTOGRAPHIER_ACTEURS' => 'Cartographier les acteurs', 'INTELLIGENCE_ECONOMIQUE' => 'Intelligence economique', 'AUTRE' => 'Autre'];
    $transport = ['SERVICE_VEHICLE' => 'Véhicule de service', 'PERSONAL_VEHICLE' => 'Véhicule personnel', 'PUBLIC_TRANSPORT' => 'Transport public', 'AIR' => 'Avion', 'OTHER' => 'Autre'];
    $listOrDash = fn ($items) => $items ? '<ul>'.collect($items)->map(fn ($i) => '<li>'.e(is_array($i) ? json_encode($i) : $i).'</li>')->implode('').'</ul>' : '<p>-</p>';
?>
<?php $__env->startSection('content'); ?>
<div class="hero"><h1>ORDRE DE MISSION</h1><p>Reference <?php echo e($m['mission_reference']); ?></p></div>

<h2>Identification</h2>
<table class="fields">
    <tr><td class="l">Mission :</td><td><?php echo e($m['title']); ?></td></tr>
    <tr><td class="l">Objectif rattache :</td><td><?php echo e($m['objective_title']); ?></td></tr>
    <tr><td class="l">Cibles planifiees :</td><td><?php echo e($targets ? collect($targets)->pluck('institution_name')->implode(' -> ') : $m['institution_name']); ?></td></tr>
    <tr><td class="l">Adresse institution :</td><td><?php echo e($m['institution_address'] ?: '-'); ?></td></tr>
    <tr><td class="l">Zone :</td><td><?php echo e($m['city_name'] ?: '-'); ?> / <?php echo e($m['department_name'] ?: '-'); ?> / <?php echo e($m['region_name'] ?: '-'); ?></td></tr>
    <tr><td class="l">Type de déplacement :</td><td><?php echo e($travelLabel); ?></td></tr>
    <tr><td class="l">Ville de rattachement :</td><td><?php echo e($m['base_city_name'] ?: '-'); ?></td></tr>
    <?php if($m['travel_scope'] === 'OUT_OF_CITY'): ?>
        <tr><td class="l">Départ :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($m['departure_at'])); ?></td></tr>
        <tr><td class="l">Retour :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($m['return_at'])); ?></td></tr>
        <tr><td class="l">Transport :</td><td><?php echo e($transport[$m['transport_mode']] ?? ($m['transport_mode'] ?: '-')); ?></td></tr>
        <tr><td class="l">Hébergement :</td><td><?php echo e($m['accommodation_required'] ? 'Oui' : 'Non'); ?></td></tr>
        <tr><td class="l">Coût estimatif :</td><td><?php echo e(number_format((float) $m['estimated_travel_cost'], 0, ',', ' ')); ?> FCFA</td></tr>
    <?php endif; ?>
    <tr><td class="l">Date prevue :</td><td><?php echo e(\App\Support\PdfFormat::date($m['scheduled_date'])); ?></td></tr>
    <tr><td class="l">Duree :</td><td><?php echo e($m['duration_hours'] ?: 2); ?> heure(s)</td></tr>
    <tr><td class="l">Validation Gate 1 :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($m['gate1_validated_at'])); ?></td></tr>
</table>

<h2>Equipe mission</h2>
<table class="fields">
    <tr><td class="l">Commercial principal :</td><td><?php echo e($m['primary_commercial_name']); ?></td></tr>
    <tr><td class="l">Contact principal :</td><td><?php echo e(collect([$m['primary_commercial_phone'], $m['primary_commercial_email']])->filter()->implode(' / ') ?: '-'); ?></td></tr>
</table>
<p class="label">Equipe associee :</p>
<?php $__empty_1 = true; $__currentLoopData = $associates; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $a): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
    <div>- <?php echo e($a->full_name); ?><?php echo e($a->phone ? ' / '.$a->phone : ''); ?><?php echo e($a->email ? ' / '.$a->email : ''); ?></div>
<?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
    <div>- Aucune personne associee</div>
<?php endif; ?>

<h2>Objectif et resultat attendu</h2>
<table class="fields">
    <tr><td class="l">Type de mission :</td><td><?php echo e($m['mission_type'] ?: 'PROSPECTION'); ?></td></tr>
    <tr><td class="l">Objectif strategique :</td><td><?php echo e($strategic[$m['strategic_objective']] ?? ($m['strategic_objective'] ?: '-')); ?></td></tr>
    <tr><td class="l">Resultat attendu :</td><td><?php echo e($m['expected_result'] ?: '-'); ?></td></tr>
    <?php if($m['description']): ?><tr><td class="l">Contexte :</td><td><?php echo e($m['description']); ?></td></tr><?php endif; ?>
</table>

<h2>Etapes de la tournee (<?php echo e(count($targets) ?: 1); ?>)</h2>
<?php $__empty_1 = true; $__currentLoopData = $targets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $i => $t): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
    <div class="card">
        <strong><?php echo e($i + 1); ?>. <?php echo e($t['institution_name']); ?> - <?php echo e($t['city_name'] ?: 'Ville non renseignee'); ?></strong>
        <div class="muted">Priorite <?php echo e(strtolower($t['priority'] ?: 'MEDIUM')); ?> / Potentiel <?php echo e(strtolower($t['potential'] ?: 'MEDIUM')); ?><?php if($t['contact_name']): ?> / Contact <?php echo e($t['contact_name']); ?><?php echo e($t['contact_role'] ? ' ('.$t['contact_role'].')' : ''); ?><?php endif; ?></div>
        <?php if($t['opportunity']): ?>
            <div style="color:#b45309;font-weight:bold;margin-top:4px">Opportunite : <?php echo e($t['opportunity']['title']); ?></div>
            <div class="muted"><?php echo e($t['opportunity']['need_description'] ?: '-'); ?></div>
        <?php endif; ?>
    </div>
<?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
    <div>1. <?php echo e($m['institution_name']); ?></div>
<?php endif; ?>

<h2>Personnes de contact ciblees</h2>
<?php $__empty_1 = true; $__currentLoopData = $contacts; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
    <div><strong><?php echo e($roles[$c['role'] ?? ''] ?? ($c['role'] ?? 'Contact')); ?></strong> - <?php echo e($c['name'] ?? '-'); ?></div>
    <?php if($line = collect([$c['phone'] ?? null, $c['email'] ?? null])->filter()->implode(' / ')): ?><div class="muted">&nbsp;&nbsp;Contact : <?php echo e($line); ?></div><?php endif; ?>
<?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
    <div>- Aucun contact cible renseigne</div>
<?php endif; ?>

<h2>Plan de visite</h2>
<p class="label">Approches :</p><?php echo $listOrDash($lists('visit_approach')); ?>

<p class="label">Questions critiques :</p><?php echo $listOrDash($lists('key_questions')); ?>

<p class="label">Messages cles a delivrer :</p><?php echo $listOrDash($lists('key_messages')); ?>


<h2>Risques et mesures</h2>
<p class="label">Hypotheses de besoin :</p><?php echo $listOrDash($lists('need_hypotheses')); ?>

<p class="label">Risques identifies :</p><?php echo $listOrDash($lists('risks')); ?>

<table class="fields"><tr><td class="l">Mesures prevues :</td><td><?php echo e($m['planned_measures'] ?: '-'); ?></td></tr></table>

<h2>Validation</h2>
<p>La presente mission est autorisee apres validation hierarchique. Le commercial est mandate pour conduire la visite, recueillir les informations utiles et produire le reporting attendu.</p>
<table class="fields">
    <tr><td class="l">Valide par :</td><td><?php echo e($validator); ?></td></tr>
    <tr><td class="l">Email validateur :</td><td><?php echo e($m['validator_email'] ?: '-'); ?></td></tr>
</table>
<p class="muted">Scannez le QR code pour controler le statut actuel de cet ordre de mission.</p>
<table style="width:100%;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;page-break-inside:avoid"><tr>
    <td style="padding:14px;vertical-align:top">
        <strong>SIGNATURE ELECTRONIQUE DU VALIDATEUR</strong><div class="muted"><?php echo e($validator); ?></div>
        <div style="margin-top:10px;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:7px;padding:8px">
            <strong style="color:#047857">SIGNE NUMERIQUEMENT</strong><div class="muted" style="font-size:6.7pt"><?php echo e($signature); ?></div>
        </div>
    </td>
    <td style="width:130px;text-align:center;padding:8px"><img src="<?php echo e($qr); ?>" style="width:112px;height:112px"><div class="muted">Scanner pour verifier</div></td>
</tr></table>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('pdf.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/runner/work/remontada-prospectia-backend/remontada-prospectia-backend/laravel/resources/views/pdf/mission-order.blade.php ENDPATH**/ ?>