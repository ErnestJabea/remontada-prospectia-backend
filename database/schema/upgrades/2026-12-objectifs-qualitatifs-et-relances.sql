-- =============================================================================
--  Mise à niveau du schéma de production — objectifs qualitatifs et relances
--
--  Reprend, sans rien supprimer ni modifier de données existantes, ce que les
--  scripts Node migrate_objectives.js (partie qualitative) et
--  migrate_followup_reminders.js ajoutaient. Ré-exécutable sans risque : chaque
--  instruction ne fait rien si l'élément existe déjà (MariaDB 10.3+).
--
--  Avant : sauvegarder la base (phpMyAdmin → Exporter).
--  Exécution : phpMyAdmin → base → Importer ce fichier, ou
--    mysql -u <utilisateur> -p <base> < 2026-12-objectifs-qualitatifs-et-relances.sql
--  Après : php artisan remontada:check doit afficher « schéma compatible ».
-- =============================================================================

-- KPI : le type « QUALITATIVE » doit être accepté (liste élargie, aucune valeur retirée).
ALTER TABLE kpis
  MODIFY COLUMN type ENUM('QUANTITATIVE','QUALITATIVE','FINANCIAL','PERCENTAGE','CALCULATED','MANUAL') NOT NULL;

-- Objectifs qualitatifs
ALTER TABLE crm_objectives
  ADD COLUMN IF NOT EXISTS objective_nature ENUM('QUANTITATIVE','QUALITATIVE') NOT NULL DEFAULT 'QUANTITATIVE' AFTER kpi_id,
  ADD COLUMN IF NOT EXISTS qualitative_criteria JSON DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS qualitative_rating ENUM('NOT_ACHIEVED','UNDER_EXPECTATIONS','ACHIEVED','EXCEEDED') DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS qualitative_evidence TEXT DEFAULT NULL;

ALTER TABLE objectif_resultats
  ADD COLUMN IF NOT EXISTS result_type ENUM('QUANTITATIVE','QUALITATIVE') NOT NULL DEFAULT 'QUANTITATIVE' AFTER date_calculated,
  ADD COLUMN IF NOT EXISTS qualitative_rating ENUM('NOT_ACHIEVED','UNDER_EXPECTATIONS','ACHIEVED','EXCEEDED') DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS qualitative_evidence TEXT DEFAULT NULL;

-- La nature d'un objectif existant découle de son KPI (comme dans migrate_objectives.js).
UPDATE crm_objectives o
  JOIN kpis k ON k.id = o.kpi_id
   SET o.objective_nature = CASE WHEN k.type = 'QUALITATIVE' THEN 'QUALITATIVE' ELSE 'QUANTITATIVE' END;

-- Relances : échéance précise en UTC (les anciennes actions gardent leur date, sans heure inventée)
ALTER TABLE crm_opportunity_actions
  ADD COLUMN IF NOT EXISTS due_at_utc DATETIME NULL;

CREATE TABLE IF NOT EXISTS followup_reminders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  action_id INT NOT NULL,
  recipient_id INT NOT NULL,
  due_at_utc DATETIME NOT NULL,
  hours_before INT NOT NULL,
  scheduled_at_utc DATETIME NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'scheduled',
  notification_id BIGINT NULL,
  UNIQUE KEY reminder_once (action_id, recipient_id, due_at_utc, hours_before),
  KEY status (status, scheduled_at_utc)
) ENGINE=InnoDB;
