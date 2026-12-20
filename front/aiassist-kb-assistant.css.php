<?php
/**
 * Nextools - Wrapper Assistente do Artigo CSS (AI Assist)
 *
 * Wrapper de asset do módulo AI Assist para GLPI 10. Delega para module_assets.php.
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

$_GET['module'] = 'aiassist';
$_GET['file']   = 'aiassist-kb-assistant.css.php';

require __DIR__ . '/module_assets.php';
