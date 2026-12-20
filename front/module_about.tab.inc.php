<?php
declare(strict_types=1);
/**
 * Aba "Sobre" genérica para módulos standalone.
 *
 * Exibe informações técnicas do módulo (nome, versão, status, ícone, autor, billing tier).
 * Uso: incluir via displayTabContentForItem com $GLOBALS['nextool_about_module_key'] definido.
 *
 * Variáveis esperadas via $GLOBALS:
 *   'nextool_about_module_key' => string (module_key do módulo)
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

$moduleKey = $GLOBALS['nextool_about_module_key'] ?? '';
if ($moduleKey === '') {
   echo __('<div class="alert alert-warning m-3">Módulo não identificado.</div>', 'nextool');
   return;
}

require_once NEXTOOL_PHP_DIR . '/inc/modulespath.inc.php';
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/basemodule.class.php';

$manager = PluginNextoolModuleManager::getInstance();
$module = $manager->getModule($moduleKey);
if (!$module) {
   echo '<div class="alert alert-warning m-3">' . __('Módulo não encontrado.', 'nextool') . '</div>';
   return;
}

// Tier pelo ModuleManager: le o billing_tier do catalogo sincronizado (fonte da verdade, a
// mesma que libera ou cobra o modulo) e so cai no getBillingTier() do codigo sem catalogo.
// Ler direto do codigo exibia "DEV" ou "FREE" em modulos PAID quando o codigo divergia.
$billingTier = strtoupper($manager->getBillingTier($moduleKey)) ?: '-';
$tierBadge = $billingTier === 'FREE'
   ? '<span class="badge bg-success text-white">FREE</span>'
   : '<span class="badge bg-warning text-white">' . PluginNextoolCompat::escape($billingTier) . '</span>';
$statusBadge = $module->isEnabled()
   ? '<span class="badge bg-success text-white">' . __('Ativo', 'nextool') . '</span>'
   : '<span class="badge bg-secondary text-white">' . __('Inativo', 'nextool') . '</span>';
?>

<?php
// Margem só no TOPO (era m-3, nos 4 lados): o card do módulo que vem acima nesta aba
// não tem margem lateral, então o m-3 recuava este bloco ~1rem à esquerda/direita e as
// bordas dos dois cards não batiam. Afetava os 37 módulos que usam esta aba genérica.
?>
<div class="mt-3">
   <div class="card">
      <div class="card-header">
         <h5 class="card-title mb-0">
            <i class="<?php echo PluginNextoolCompat::escape($module->getIcon()); ?> me-2"></i>
            <?php echo PluginNextoolCompat::escape($module->getName()); ?>
         </h5>
      </div>
      <div class="card-body">
         <table class="table table-sm mb-0">
            <tr>
               <th style="width:200px"><?php echo __('Status', 'nextool'); ?></th>
               <td><?php echo $statusBadge; ?></td>
            </tr>
            <tr>
               <th><?php echo __('Nome', 'nextool'); ?></th>
               <td><?php echo PluginNextoolCompat::escape($module->getName()); ?></td>
            </tr>
            <tr>
               <th><?php echo __('Chave do módulo', 'nextool'); ?></th>
               <td><code><?php echo PluginNextoolCompat::escape($module->getModuleKey()); ?></code></td>
            </tr>
            <tr>
               <th><?php echo __('Versão', 'nextool'); ?></th>
               <td><?php echo PluginNextoolCompat::escape($module->getVersion()); ?></td>
            </tr>
            <tr>
               <th><?php echo __('Autor', 'nextool'); ?></th>
               <td><?php
                  if (defined('NEXTOOL_AUTHOR_URL') && NEXTOOL_AUTHOR_URL !== '') {
                     echo '<a href="' . PluginNextoolCompat::escape(NEXTOOL_AUTHOR_URL) . '" target="_blank" rel="noopener" class="text-decoration-underline">' . PluginNextoolCompat::escape($module->getAuthor()) . '</a>';
                  } else {
                     echo PluginNextoolCompat::escape($module->getAuthor());
                  }
               ?></td>
            </tr>
            <?php
            // Criador original (módulo nascido de trabalho de terceiro): só aparece quando o módulo informa.
            $original = method_exists($module, 'getOriginalAuthor') ? (array) $module->getOriginalAuthor() : [];
            $origName = trim((string) ($original['name'] ?? ''));
            $origUrl  = trim((string) ($original['url'] ?? ''));
            if ($origName !== ''):
            ?>
            <tr>
               <th><?php echo __('Baseado em', 'nextool'); ?></th>
               <td><?php
                  $label = PluginNextoolCompat::escape($origName);
                  if ($origUrl !== '' && preg_match('#^https://#i', $origUrl)) {
                     $label = '<a href="' . PluginNextoolCompat::escape($origUrl) . '" target="_blank" rel="noopener" class="text-decoration-underline">' . $label . '</a>';
                  }
                  echo sprintf(PluginNextoolCompat::escape(__('Trabalho original de %s', 'nextool')), $label);
               ?></td>
            </tr>
            <?php endif; ?>
            <tr>
               <th><?php echo __('Tier de cobrança', 'nextool'); ?></th>
               <td><?php echo $tierBadge; ?></td>
            </tr>
            <tr>
               <th><?php echo __('Descrição', 'nextool'); ?></th>
               <td><?php echo PluginNextoolCompat::escape($module->getDescription()); ?></td>
            </tr>
         </table>
      </div>
   </div>
</div>
