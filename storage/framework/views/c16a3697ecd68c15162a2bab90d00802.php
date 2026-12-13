<?php $__env->startSection('title', "Rapport d'activité ".($r['code'] ?? '')); ?>
<?php $__env->startSection('subtitle', "Rapport d'Activité Commerciale — ".($r['code'] ?: 'RAPPORT #'.$r['id'])); ?>
<?php
    $statuses = ['BROUILLON_AUTO' => 'Brouillon automatique', 'A_COMPLETER' => 'A completer', 'DRAFT' => 'Brouillon', 'SUBMITTED' => 'Soumis', 'SOUMIS' => 'Soumis', 'EN_VALIDATION' => 'En validation', 'CORRECTION_DEMANDEE' => 'Correction demandee', 'VALIDATED' => 'Valide', 'VALIDE' => 'Valide', 'REJECTED' => 'Rejete', 'REJETE' => 'Rejete', 'ARCHIVED' => 'Archive', 'ARCHIVE' => 'Archive'];
    $code = strtoupper(trim((string) $r['status']));
    $color = in_array($code, ['VALIDE', 'VALIDATED']) ? '#047857' : (in_array($code, ['REJETE', 'REJECTED', 'CORRECTION_DEMANDEE']) ? '#b91c1c' : '#d97706');
    $block = fn ($label, $text) => $text ? '<p class="label">'.e($label).'</p><div class="block">'.e($text).'</div>' : '';
?>
<?php $__env->startSection('content'); ?>
<div class="hero"><h1>RAPPORT D'ACTIVITE</h1><p style="color:<?php echo e($color); ?>">STATUT : <?php echo e(mb_strtoupper($statuses[$code] ?? $r['status'])); ?></p></div>

<h2>Identification</h2>
<table class="fields">
    <tr><td class="l">Code Rapport :</td><td><?php echo e($r['code']); ?></td><td class="l">Type :</td><td><?php echo e($r['report_type'] === 'mission_report' ? 'Mission' : 'Activité'); ?></td></tr>
    <tr><td class="l">Commercial :</td><td><?php echo e($r['commercial_name']); ?></td><td class="l">Créé le :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($r['created_at'])); ?></td></tr>
    <tr><td class="l">Date début :</td><td><?php echo e(\App\Support\PdfFormat::date($r['period_start'])); ?></td><td class="l">Date fin :</td><td><?php echo e(\App\Support\PdfFormat::date($r['period_end'])); ?></td></tr>
</table>

<?php if($r['mission_id']): ?>
    <h2>Rappel de la mission</h2>
    <table class="fields">
        <tr><td class="l">Mission :</td><td><?php echo e($r['mission_title']); ?></td><td class="l">Objectif lié :</td><td><?php echo e($r['objective_title']); ?></td></tr>
        <tr><td class="l">Institution ciblée :</td><td><?php echo e($r['institution_name']); ?></td><td class="l">Date mission :</td><td><?php echo e(\App\Support\PdfFormat::date($r['scheduled_date'])); ?></td></tr>
        <tr><td class="l">Zone :</td><td><?php echo e($r['city_name'] ?: '-'); ?> / <?php echo e($r['department_name'] ?: '-'); ?> / <?php echo e($r['region_name'] ?: '-'); ?></td><td class="l">Durée :</td><td><?php echo e($r['duration_hours'] ?: 2); ?> heure(s)</td></tr>
    </table>
<?php else: ?>
    <h2>Institution cible</h2>
    <table class="fields"><tr><td class="l">Nom Institution :</td><td><?php echo e($r['institution_name'] ?: '-'); ?></td></tr><tr><td class="l">Adresse :</td><td><?php echo e($r['institution_address'] ?: '-'); ?></td></tr></table>
<?php endif; ?>

<h2>Déroulement et Synthèse</h2>
<?php echo $block('Résumé exécutif', $r['executive_summary']); ?>

<?php echo $block('Résultats obtenus', $r['results']); ?>

<?php echo $block('Personnes rencontrées / Administrations visitées', $r['persons_met'] ?: $r['administrations_visited']); ?>

<?php if($r['diagnosis']): ?><h2>Diagnostic et Constats</h2><?php echo $block('Analyse documentaire et terrain', $r['diagnosis']); ?><?php endif; ?>
<?php if($r['difficulties']): ?><h2>Difficultés rencontrées</h2><?php echo $block('Obstacles et contraintes', $r['difficulties']); ?><?php endif; ?>
<?php if($r['recommendations'] || $r['next_steps']): ?>
    <h2>Recommandations et Suites proposées</h2>
    <?php echo $block('Recommandations', $r['recommendations']); ?>

    <?php echo $block('Suites à donner / Actions de suivi', $r['next_steps']); ?>

<?php endif; ?>

<?php if(count($opps)): ?>
    <h2>Opportunités détectées ou rattachées</h2>
    <?php $__currentLoopData = $opps; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $o): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
        <div class="card"><strong><?php echo e($o->title); ?></strong>
            <div class="muted">Lien: <?php echo e($o->relation_type); ?> | Montant: <?php echo e(number_format((float) $o->estimated_amount, 0, ',', ' ')); ?> XAF | Priorite: <?php echo e($o->priority); ?> | Statut: <?php echo e($o->status); ?></div></div>
    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
<?php endif; ?>

<h2>Approbation et Suivi (GATE 2)</h2>
<table class="fields">
    <tr><td class="l">Soumis par :</td><td><?php echo e($r['submitted_by_name'] ?: '-'); ?></td><td class="l">Date soumission :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($r['submitted_at'])); ?></td></tr>
    <tr><td class="l">Approuvé par :</td><td><?php echo e($r['validated_by_name'] ?: '-'); ?></td><td class="l">Date approbation :</td><td><?php echo e(\App\Support\PdfFormat::dateTime($r['validated_at'])); ?></td></tr>
</table>
<?php echo $block('Motif du rejet', $r['rejection_reason']); ?>

<?php echo $block('Commentaire de correction demandée', $r['correction_comment']); ?>

<?php $__env->stopSection(); ?>

<?php echo $__env->make('pdf.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/runner/work/remontada-prospectia-backend/remontada-prospectia-backend/laravel/resources/views/pdf/report.blade.php ENDPATH**/ ?>