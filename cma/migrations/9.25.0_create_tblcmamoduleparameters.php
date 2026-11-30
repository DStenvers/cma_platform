<?php
/**
 * Migration 9.25.0: (vervallen) tblCMAModuleParameters aanmaken
 *
 * Deze migratie maakte een tabel voor de module-parameters aan. Die staan sinds migratie 9.27.0 in data/module_settings.json (scherm
 * Module-instellingen), dus een nieuwe installatie krijgt de tabel niet meer: hij zou nooit gelezen worden. Sites die deze migratie al
 * hebben gedraaid houden hun tabel; 9.27.0 neemt de rijen daaruit over (en uit de klassieke tblModuleParameters als die er nog staat).
 */
echo "  ⊘ Overgeslagen: de module-instellingen staan in data/module_settings.json (migratie 9.27.0)\n";
return ['success' => true, 'message' => 'Vervallen: module-instellingen staan in data/module_settings.json (9.27.0)'];
