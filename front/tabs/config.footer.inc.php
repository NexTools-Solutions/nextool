<?php
declare(strict_types=1);
/**
 * Rodapé da configuração do NexTool: links fixos (a ficha técnica do ambiente saiu em 2026-11-22). Desenhado por
 * PluginNextoolMainConfig::displayTabContentForItem() no fim de TODA aba da página (as da base e as
 * de configuração dos módulos); nasceu na aba Sobre e foi para todas em 2026-10-13.
 * Autossuficiente: não depende das variáveis do config.form.php (as abas de módulo não passam por ele).
 * Quem não tem acesso às abas administrativas (perfil só de módulo) não vê o link "Minhas licenças",
 * que leva a uma aba que ele não abre.
 * mt-3: a linha separadora precisa de distância do que vem antes. Nas abas da base o conteúdo já termina com
 * margem (colapsa, nada muda); nas abas de módulo ele termina no card, e sem isso a linha some colada nele.
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

require_once NEXTOOL_PHP_DIR . '/inc/compat.class.php';

$nextoolFooterEsc   = static fn($v): string => (string) PluginNextoolCompat::escape((string) $v);
// Atalho das licenças: mesmo bit da aba Licenciamento ("Ver licença").
$nextoolFooterAdmin = PluginNextoolPermissionManager::canViewLicense();
// Atalho do catálogo: a mesma porta do item "Módulos" do menu (o rodapé também aparece nas páginas dos
// módulos, abertas por quem só os usa).
$nextoolFooterCatalog = PluginNextoolPermissionManager::canViewCatalog();
$nextoolFooterWeb   = PluginNextoolCompat::webDir() . '/front/nextoolconfig.form.php?id=1&forcetab=';
?>
<?php // Sem a classe `small` no bloco: o GLPI 10 tem `#page .small { width: 1% }`, que espremia o rodapé numa
      // coluna de 9px. A fonte menor vem do estilo próprio.
      // Só os links (owner, 2026-11-22): versão da base, GLPI/PHP e código do ambiente saíram daqui, porque em tela
      // menor empilhavam e o rodapé ficava feio. A versão segue no topo da página e o código do ambiente, na aba
      // Licenciamento. ?>
<div class="nextool-config-footer d-flex flex-wrap align-items-center gap-3 text-muted border-top pt-3 mt-3 mx-3 mb-3" style="font-size: .875em;">
   <span class="ms-auto text-end" style="flex: 1 1 0; min-width: 16rem;">
      <?php if ($nextoolFooterAdmin): ?>
      <a href="<?php echo $nextoolFooterEsc($nextoolFooterWeb . rawurlencode('PluginNextoolMainConfig$3')); ?>" class="text-decoration-underline"><?php echo __('Minhas licenças', 'nextool'); ?></a> ·
      <?php endif; ?>
      <?php if ($nextoolFooterCatalog): ?>
      <a href="<?php echo $nextoolFooterEsc($nextoolFooterWeb . rawurlencode('PluginNextoolMainConfig$1')); ?>" class="text-decoration-underline"><?php echo __('Módulos', 'nextool'); ?></a> ·
      <?php endif; ?>
      <a href="<?php echo $nextoolFooterEsc(NEXTOOL_RELEASES_URL); ?>" target="_blank" rel="noopener" class="text-decoration-underline">Releases</a>
      · <a href="<?php echo $nextoolFooterEsc(NEXTOOL_TERMS_URL); ?>" target="_blank" rel="noopener" class="text-decoration-underline"><?php echo __('Termos de uso', 'nextool'); ?></a>
      · <?php echo sprintf(__('Desenvolvido por %s', 'nextool'),
            '<a href="' . $nextoolFooterEsc(NEXTOOL_AUTHOR_URL) . '" target="_blank" rel="noopener" class="text-decoration-underline">' . $nextoolFooterEsc(NEXTOOL_AUTHOR_NAME) . '</a>'
            . ' · <a href="' . $nextoolFooterEsc(NEXTOOL_SITE_URL) . '" target="_blank" rel="noopener" class="text-decoration-underline">NexTool Solutions</a>'); ?>
   </span>
</div>
