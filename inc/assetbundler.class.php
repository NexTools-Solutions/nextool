<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Asset Bundler
 * -------------------------------------------------------------------------
 * Colapsa os N assets de módulos registrados em $PLUGIN_HOOKS (add_javascript
 * e add_css apontando para front/module_assets.php) em UMA URL de bundle por
 * tipo (front/module_bundle.php), reduzindo ~16-27 requests por page load
 * (cada um com bootstrap completo do GLPI) para 2.
 *
 * Como funciona:
 *  - Os módulos continuam registrando seus assets normalmente no onInit
 *    (getJsPath/getCssPath, com gates por página e stamps fv=).
 *  - Após loadActiveModules(), collapseHooks() varre as entradas, junta as
 *    bundláveis numa lista "mod:file,mod:file,..." e as substitui pela URL
 *    do bundle. O hash h= deriva das URLs originais COMPLETAS (que carregam
 *    os fv= individuais) - qualquer asset que mude muda a URL do bundle e
 *    invalida o cache do browser na hora.
 *  - Entradas com &nobundle=1 (ex.: chat-widget do aiassist, que é no-store
 *    por ter estado dinâmico) e entradas que não passam pelo
 *    module_assets.php (ex.: nextool-tabs.css.php) ficam de fora, intactas.
 *
 * Pré-requisito dos wrappers bundláveis: early-exit com `return;` (NUNCA
 * `exit;`, que mataria o bundle inteiro no meio).
 * -------------------------------------------------------------------------
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolAssetBundler {

   /** Mínimo de assets bundláveis para valer o desvio (1 só = mantém direto). */
   private const MIN_BUNDLE = 2;

   /** Máximo de assets por URL: o module_bundle.php recusa mais que isso, e collapseHooks() divide em lotes. */
   public const MAX_ITEMS = 40;

   /**
    * Substitui as entradas module_assets.php dos hooks por 1 URL de bundle
    * por tipo. Chamar APÓS loadActiveModules() (todos os onInit já rodaram).
    */
   public static function collapseHooks(): void {
      global $PLUGIN_HOOKS;

      // Sem sessão (página de erro anônima, que o core monta com Html::nullHeader e
      // os add_css/add_javascript normais): module_assets.php e module_bundle.php
      // exigem login e responderiam 401 a cada asset. Retira as entradas em vez de
      // emitir requisição perdida. Vale para os 3 majors (no GLPI 10 seriam N
      // pedidos individuais), por isso vem antes do corte de versão abaixo.
      if (!Session::getLoginUserID()) {
         self::dropAuthenticatedAssets();
         return;
      }

      // SOMENTE GLPI 11. O GLPI 10 valida o asset de plugin com
      // `file_exists($plugin_root_dir . "/{$file}")` (src/Html.php, add_javascript/add_css) --
      // e a URL do bundle carrega query string, então o caminho testado inclui o
      // "?type=js&files=..." e o file_exists dá false. Resultado no G10: o asset NÃO é
      // emitido (CSS/JS dos módulos somem da página) e ainda sai um
      // "file not found from plugin nextool!" no log. ATENÇÃO: as URLs individuais
      // (front/module_assets.php?module=...) TAMBÉM têm query string e caem no mesmo
      // file_exists() -- no G10 elas NÃO funcionam. Módulo com asset que precisa valer no
      // GLPI 10 registra lá um wrapper REAL da base (front/<modulo>-<asset>.php, que delega ao
      // module_assets.php): columnresize, aiassist e smartassign fazem assim.
      // Portar o bundle para o G10 exige uma URL SEM query string (o hash de invalidação
      // teria de sair da URL), o que é um desenho à parte. Ver pendência do bundle no G10.
      if ((int) explode('.', GLPI_VERSION)[0] < 11) {
         return;
      }

      $map = [
         'add_javascript' => 'js',
         'add_css'        => 'css',
      ];

      foreach ($map as $hook => $type) {
         $entries = $PLUGIN_HOOKS[$hook]['nextool'] ?? null;
         if (!is_array($entries) || count($entries) < self::MIN_BUNDLE) {
            continue;
         }

         $bundleItems = [];
         $keep        = [];
         $stamps      = [];

         foreach ($entries as $url) {
            if (!is_string($url)
                || strpos($url, 'front/module_assets.php?') === false
                || strpos($url, 'nobundle=1') !== false) {
               $keep[] = $url;
               continue;
            }
            $query = parse_url($url, PHP_URL_QUERY);
            $params = [];
            if (is_string($query)) {
               parse_str($query, $params);
            }
            $mod  = (string) ($params['module'] ?? '');
            $file = (string) ($params['file'] ?? '');
            if ($mod === '' || $file === '') {
               $keep[] = $url;
               continue;
            }
            $bundleItems[] = $mod . ':' . $file;
            $stamps[]      = $url; // URL completa: inclui fv= (todos os fatores)
         }

         if (count($bundleItems) < self::MIN_BUNDLE) {
            continue; // nada (ou só 1) bundlável: mantém como está
         }

         $stampChunks = array_chunk($stamps, self::MAX_ITEMS);
         foreach (array_chunk($bundleItems, self::MAX_ITEMS) as $i => $chunk) {
            $hash = substr(md5(implode('|', $stampChunks[$i])), 0, 12);
            $keep[] = 'front/module_bundle.php?type=' . $type
               . '&files=' . rawurlencode(implode(',', $chunk))
               . '&h=' . $hash;
         }

         $PLUGIN_HOOKS[$hook]['nextool'] = $keep;
      }
   }

   /**
    * Remove dos hooks as entradas servidas pelo module_assets.php (inclusive as
    * nobundle=1): todas exigem sessão. O que é público (wrappers da base, assets
    * por module_ajax.php com endpoint próprio, ex.: branding) fica intacto.
    */
   private static function dropAuthenticatedAssets(): void {
      global $PLUGIN_HOOKS;

      foreach (['add_javascript', 'add_css'] as $hook) {
         $entries = $PLUGIN_HOOKS[$hook]['nextool'] ?? null;
         if (!is_array($entries)) {
            continue;
         }
         $PLUGIN_HOOKS[$hook]['nextool'] = array_values(array_filter(
            $entries,
            static fn ($url): bool => !is_string($url)
               || strpos($url, 'front/module_assets.php?') === false
         ));
      }
   }
}
