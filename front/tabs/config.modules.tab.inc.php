<?php
declare(strict_types=1);
/**
 * Aba Módulos do Nextool.
 * Contexto/variáveis esperadas: $nextool_is_standalone, $nextool_standalone_output_tab,
 * $canViewAnyModule, $firstTabKey, $nextool_hero_standalone, $stats, $canManageModules,
 * $requiresPolicyAcceptance, $canManageAdminTabs, $modulesState, $modulesUnlocked.
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */
?>

<!-- TAB 1: Módulos -->
<?php $show_modulos = (!$nextool_is_standalone || $nextool_standalone_output_tab === 'modules') && $canViewAnyModule; if ($show_modulos): ?>
<?php if (!$nextool_is_standalone): ?><div class="tab-pane fade<?php echo $firstTabKey === 'modules' ? ' show active' : ''; ?>" id="rt-tab-modulos" role="tabpanel" aria-labelledby="rt-tab-modulos-link"><?php endif; ?>
   <div class="d-flex flex-column gap-3">

      <?php echo $nextool_hero_standalone; ?>

      <div class="card shadow-sm nextool-tab-card">
         <div class="card-header mb-3 pt-2 border-top rounded-0">
            <h4 class="card-title ms-5 mb-0">
               <div class="ribbon ribbon-bookmark ribbon-top ribbon-start bg-purple s-1">
                  <i class="fs-2x ti ti-puzzle"></i>
               </div>
               <span><?php echo __('Módulos Disponíveis', 'nextool'); ?></span>
            </h4>
         </div>
         <div class="card-body">
            <?php if (!$canManageModules): ?>
               <div class="alert alert-info">
                  <i class="ti ti-info-circle me-2"></i>
                  <?php echo __('Você possui acesso somente leitura. Os botões de download, instalação e atualização permanecem desabilitados.', 'nextool'); ?>
               </div>
            <?php endif; ?>
            <?php if ($requiresPolicyAcceptance): ?>
               <div class="d-flex justify-content-center">
                  <div class="text-center p-4 rounded" style="max-width: 600px; width: 100%; background-color: #eef4fb; border: 1px solid #cfe0f3; color: #1f3a56;">
                     <p class="mb-3">
                        <?php echo __('Vincule este ambiente à sua conta NexTool para ativar e liberar os módulos oficiais.', 'nextool'); ?>
                     </p>
                     <?php if ($canManageAdminTabs): ?>
                        <button type="button" class="btn btn-primary"
                                data-bs-toggle="modal" data-bs-target="#nextool-account-link-modal" onclick="nextoolRefreshLinkStatus();">
                           <i class="ti ti-user-check me-1"></i>
                           <?php echo __('Vincular conta', 'nextool'); ?>
                        </button>
                     <?php else: ?>
                        <div class="text-muted small mt-2">
                           <i class="ti ti-lock me-1"></i>
                           <?php echo __('Somente usuários com permissão de gerenciamento podem liberar o catálogo de módulos.', 'nextool'); ?>
                        </div>
                     <?php endif; ?>
                  </div>
               </div>
            <?php elseif (empty($modulesState) && empty($modulesUnlocked)): ?>
               <?php // Catálogo local ainda vazio (nunca sincronizou): não é falta de acesso do perfil. ?>
               <div class="alert alert-info mb-0">
                  <i class="ti ti-refresh me-2"></i>
                  <?php if ($canManageModules): ?>
                     <?php echo __('O catálogo de módulos ainda não foi carregado neste ambiente. Clique em Sincronizar para buscar os módulos disponíveis.', 'nextool'); ?>
                  <?php else: ?>
                     <?php echo __('O catálogo de módulos ainda não foi carregado neste ambiente. Peça a quem administra o NexTool para clicar em Sincronizar.', 'nextool'); ?>
                  <?php endif; ?>
               </div>
            <?php elseif (empty($modulesState)): ?>
               <div class="alert alert-info mb-0">
                  <i class="ti ti-info-circle me-2"></i>
                  <?php echo __('Nenhum módulo está disponível para este perfil no momento. Solicite ao administrador a liberação de acesso.', 'nextool'); ?>
               </div>
            <?php else: ?>
               <?php
                  // Contadores dos chips - calculados server-side
                  $fc = ['enabled' => 0, 'disabled' => 0, 'download' => 0, 'install' => 0, 'update' => 0, 'free' => 0, 'licensed' => 0, 'dev' => 0];
                  $categoryCounters = [];
                  foreach ($modulesState as $m) {
                     $tier = strtoupper($m['billing_tier'] ?? '');
                     if (!empty($m['is_enabled']))                                   $fc['enabled']++;
                     if (!empty($m['is_installed']) && empty($m['is_enabled']))       $fc['disabled']++;
                     if (empty($m['module_downloaded']) && !empty($m['can_download'])) $fc['download']++;
                     if (!empty($m['module_downloaded']) && empty($m['is_installed'])) $fc['install']++;
                     if (!empty($m['update_available']))                              $fc['update']++;
                     if ($tier === 'FREE')                                            $fc['free']++;
                     if ($tier === 'DEV')                                             $fc['dev']++;
                     if ($tier !== 'FREE' && $tier !== 'DEV')                         $fc['licensed']++;
                     // category pode trazer VÁRIAS categorias separadas por vírgula (N:N):
                     // conta o módulo em cada uma. Valor único vira lista de 1 elemento
                     // (retrocompatível com o catálogo antigo, 1 categoria por módulo).
                     foreach (array_filter(array_map('trim', explode(',', (string) ($m['category'] ?? '')))) as $cat) {
                        $categoryCounters[$cat] = ($categoryCounters[$cat] ?? 0) + 1;
                     }
                  }
                  $isDevEnvironment = isset($licenseTier) && PluginNextoolLicenseValidator::isDevPlan($licenseTier);

                  // Filtros de estado ordenados por contagem (desc), ocultar zeros
                  $stateChips = [
                     ['key' => 'enabled',  'label' => __('Ativado', 'nextool'),     'icon' => 'ti ti-player-play',    'btn' => 'btn-outline-success', 'badge' => 'bg-success text-white', 'count' => $fc['enabled']],
                     ['key' => 'disabled', 'label' => __('Desativado', 'nextool'),   'icon' => 'ti ti-player-pause',   'btn' => 'btn-outline-warning', 'badge' => 'bg-warning text-white', 'count' => $fc['disabled']],
                     ['key' => 'download', 'label' => __('Download', 'nextool'),     'icon' => 'ti ti-cloud-download', 'btn' => 'btn-outline-secondary', 'badge' => 'bg-secondary text-white', 'count' => $fc['download']],
                     ['key' => 'install',  'label' => __('Instalar', 'nextool'),     'icon' => 'ti ti-download',       'btn' => 'btn-outline-primary', 'badge' => 'bg-primary text-white', 'count' => $fc['install']],
                     ['key' => 'update',   'label' => __('Atualização', 'nextool'),  'icon' => 'ti ti-arrow-up',       'btn' => 'btn-outline-info',    'badge' => 'bg-info text-white', 'count' => $fc['update']],
                  ];
                  usort($stateChips, function($a, $b) { return $b['count'] - $a['count']; });

                  // Filtros de tipo ordenados por contagem (desc), ocultar zeros
                  $tierChips = [
                     ['key' => 'free',     'label' => __('Gratuito', 'nextool'),     'icon' => 'ti ti-free-rights',    'btn' => 'btn-outline-teal',      'badge' => 'bg-teal text-white',      'count' => $fc['free']],
                     ['key' => 'licensed', 'label' => __('Licenciado', 'nextool'),   'icon' => 'ti ti-certificate',    'btn' => 'btn-outline-licensing',  'badge' => 'bg-licensing text-white', 'count' => $fc['licensed']],
                  ];
                  // Fora do plano Desenvolvimento o chip aparece quando há DEV nomeado em licença.
                  if ($isDevEnvironment || $fc['dev'] > 0) {
                     $tierChips[] = ['key' => 'dev', 'label' => __('Em desenvolvimento', 'nextool'), 'icon' => 'ti ti-code', 'btn' => 'btn-outline-dev', 'badge' => 'bg-dev text-white', 'count' => $fc['dev']];
                  }
                  usort($tierChips, function($a, $b) { return $b['count'] - $a['count']; });

                  // Categorias ordenadas por contagem (desc)
                  arsort($categoryCounters);
               ?>
               <div class="mb-3" id="nextool-module-filter-bar">
                  <div class="input-group mb-2">
                     <span class="input-group-text bg-white border-end-0">
                        <i class="ti ti-search text-muted"></i>
                     </span>
                     <input type="text"
                            class="form-control border-start-0"
                            id="nextool-module-search"
                            placeholder="<?php echo __('Buscar módulo por nome ou descrição...', 'nextool'); ?>"
                            autocomplete="off">
                  </div>
                  <div class="d-flex gap-2 flex-wrap" id="nextool-module-chips">
                     <?php foreach ($stateChips as $chip): if ($chip['count'] <= 0) continue; ?>
                     <button type="button" class="btn btn-sm <?php echo $chip['btn']; ?> nextool-filter-chip rounded-pill" data-filter="<?php echo $chip['key']; ?>">
                        <i class="<?php echo $chip['icon']; ?> me-1"></i><?php echo $chip['label']; ?> <span class="badge <?php echo $chip['badge']; ?> ms-1"><?php echo $chip['count']; ?></span>
                     </button>
                     <?php if ($chip['key'] === 'update'): ?>
                     <!-- "Atualizar todos" (#284): nasce oculto; o JS conta os cards com o botão
                          Atualizar HABILITADO (mesmas regras de permissão, licença e versão
                          mínima do card) e só mostra com 2 ou mais. -->
                     <button type="button" class="btn btn-sm btn-info rounded-pill d-none" id="nextool-update-all-btn">
                        <i class="ti ti-refresh me-1"></i><?php echo __('Atualizar todos', 'nextool'); ?> <span class="badge bg-white text-dark ms-1" id="nextool-update-all-count">0</span>
                     </button>
                     <?php endif; ?>
                     <?php endforeach; ?>

                     <span class="border-start mx-1 d-none d-md-block" style="height:24px"></span>

                     <?php foreach ($tierChips as $chip): if ($chip['count'] <= 0) continue; ?>
                     <button type="button" class="btn btn-sm <?php echo $chip['btn']; ?> nextool-filter-chip rounded-pill" data-filter="<?php echo $chip['key']; ?>">
                        <i class="<?php echo $chip['icon']; ?> me-1"></i><?php echo $chip['label']; ?> <span class="badge <?php echo $chip['badge']; ?> ms-1"><?php echo $chip['count']; ?></span>
                     </button>
                     <?php endforeach; ?>

                     <?php if (!empty($categoryCounters)): ?>
                     <span class="border-start mx-1 d-none d-md-block" style="height:24px"></span>
                     <?php foreach ($categoryCounters as $catName => $catCount): if ($catCount <= 0) continue; ?>
                     <button type="button" class="btn btn-sm nextool-filter-chip nextool-chip-category rounded-pill" data-filter="category" data-category="<?php echo PluginNextoolCompat::escape($catName); ?>">
                        <?php echo PluginNextoolCompat::escape($catName); ?> <span class="badge nextool-chip-category-badge ms-1"><?php echo $catCount; ?></span>
                     </button>
                     <?php endforeach; ?>
                     <?php endif; ?>
                  </div>
               </div>
               <?php
                  // Prontidão para a próxima major do GLPI (12): só aparece quando há módulo instalado que
                  // não a declara. Abaixo do 12 é preparação ("se migrar..."); no 12 são os bloqueados agora.
                  require_once NEXTOOL_PHP_DIR . '/inc/majorreadiness.class.php';
                  $nextoolReadiness = PluginNextoolMajorReadiness::withoutReady(PluginNextoolMajorReadiness::report());
                  if ((int)($nextoolReadiness['count'] ?? 0) > 0):
                     $rdTarget    = (int)$nextoolReadiness['target'];
               ?>
               <div class="mb-3" id="nextool-major-readiness">
                  <a class="d-inline-flex align-items-center gap-2 text-decoration-none text-reset" data-bs-toggle="collapse"
                     href="#nextool-major-readiness-body" role="button" aria-expanded="false" aria-controls="nextool-major-readiness-body">
                     <i class="ti ti-chevron-down nextool-collapse-indicator"></i>
                     <strong><?php echo PluginNextoolCompat::escape(sprintf(__('Compatibilidade com o GLPI %d', 'nextool'), $rdTarget)); ?></strong>
                     <span class="badge bg-warning text-white"><?php echo PluginNextoolCompat::escape(PluginNextoolMajorReadiness::summaryLabel($nextoolReadiness)); ?></span>
                  </a>
                  <div class="collapse mt-2" id="nextool-major-readiness-body">
                     <div class="alert alert-warning mb-0">
                        <?php if (!empty($nextoolReadiness['ready'])): ?>
                           <p class="mb-1">
                              <?php // Só no próprio major-alvo: na preparação withoutReady() já tirou esta lista. ?>
                              <strong><?php echo PluginNextoolCompat::escape(__('Com versão compatível no catálogo (clique em Atualizar no card):', 'nextool')); ?></strong>
                              <?php echo PluginNextoolCompat::escape(implode(', ', array_map(
                                 static fn(string $rk): string => $nextoolReadiness['modules'][$rk]['name'] . ' ' . $nextoolReadiness['modules'][$rk]['catalog_version'],
                                 $nextoolReadiness['ready']
                              ))); ?>
                           </p>
                        <?php endif; ?>
                        <?php if (!empty($nextoolReadiness['waiting'])): ?>
                           <p class="mb-0">
                              <strong><?php echo PluginNextoolCompat::escape(sprintf(__('Ainda sem versão para o GLPI %d:', 'nextool'), $rdTarget)); ?></strong>
                              <?php echo PluginNextoolCompat::escape(implode(', ', array_map(
                                 static fn(string $wk): string => $nextoolReadiness['modules'][$wk]['name'],
                                 $nextoolReadiness['waiting']
                              ))); ?>
                           </p>
                        <?php endif; ?>
                     </div>
                  </div>
               </div>
               <?php endif; ?>
               <?php
                  // Anúncio antes do download de módulo gratuito (#283): dados para o popup, como JSON (sem JS inline).
                  // Desde a #301 o popup abre em todo Download (jornada de um clique), então o bloco sai sempre,
                  // mesmo vazio.
                  $nextoolDownloadAds = PluginNextoolDownloadAds::payloadForPage();
               ?>
               <script type="application/json" id="nextool-download-ads-data"><?php
                  echo json_encode($nextoolDownloadAds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
               ?></script>
               <?php
                  // Popup de atualização: dados dos módulos com versão nova (links dos botões de ação, vídeo do
                  // próprio módulo e notas da versão), como JSON (sem JS inline).
                  $nextoolUpdatePopupData = [];
                  foreach ($modulesState as $nextoolUpdMod) {
                     if (empty($nextoolUpdMod['update_available'])) {
                        continue;
                     }
                     $nextoolUpdatePopupData[(string) $nextoolUpdMod['module_key']] = [
                        'website_url'   => $nextoolUpdMod['website_url'] ?? null,
                        'changelog_url' => $nextoolUpdMod['changelog_url'] ?? null,
                        'video_id'      => $nextoolUpdMod['video_id'] ?? null,
                        'video_title'   => $nextoolUpdMod['video_title'] ?? null,
                        // Capa servida pelo próprio plugin (cache local); sem ela o popup desenha a capa padrão.
                        'video_image_url' => !empty($nextoolUpdMod['video_id'])
                           ? PluginNextoolDownloadAds::imageUrl($nextoolUpdMod['video_image_sha256'] ?? null) : null,
                        'notes'         => $nextoolUpdMod['release_notes'] ?? null,
                        'icon'          => (string) ($nextoolUpdMod['icon'] ?? ''),
                     ];
                  }
               ?>
               <script type="application/json" id="nextool-module-update-data"><?php
                  echo json_encode((object) $nextoolUpdatePopupData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
               ?></script>
               <div class="row g-3">
                  <?php foreach ($modulesState as $module):
                     $tier = strtoupper($module['billing_tier'] ?? 'FREE');
                     if ($tier === 'DEV') {
                        $borderClass = 'nextool-border-dev';
                        $tierColor = 'nextool-color-dev';
                     } elseif ($module['is_paid']) {
                        $borderClass = 'nextool-border-paid';
                        $tierColor = 'nextool-color-paid';
                     } else {
                        $borderClass = 'nextool-border-free';
                        $tierColor = 'nextool-color-free';
                     }
                  ?>
                  <?php
                     // Badge e preco
                     if ($tier === 'DEV') {
                        $ribbonLabel = __('DEV', 'nextool');
                        $ribbonClass = 'nextool-ribbon-dev';
                     } elseif ($module['is_paid']) {
                        $ribbonLabel = __('LICENCIADO', 'nextool');
                        $ribbonClass = 'nextool-ribbon-paid';
                     } else {
                        $ribbonLabel = __('GRÁTIS', 'nextool');
                        $ribbonClass = 'nextool-ribbon-free';
                     }

                     $dlCount = (int)($module['download_count'] ?? 0);
                     $features = $module['features'] ?? [];
                     $screenshotUrl = $module['screenshot_url'] ?? '';
                     $moduleCategory = $module['category'] ?? '';
                  ?>
                  <div class="col-md-6 nextool-module-card"
                       data-module-name="<?php echo strtolower(PluginNextoolCompat::escape($module['name'])); ?>"
                       data-module-desc="<?php echo strtolower(PluginNextoolCompat::escape($module['description'])); ?>"
                       data-module-enabled="<?php echo $module['is_enabled'] ? '1' : '0'; ?>"
                       data-module-installed="<?php echo $module['is_installed'] ? '1' : '0'; ?>"
                       data-module-downloaded="<?php echo $module['module_downloaded'] ? '1' : '0'; ?>"
                       data-module-can-download="<?php echo !empty($module['can_download']) ? '1' : '0'; ?>"
                       data-module-install-ready="<?php echo (!$module['is_installed'] && $module['module_downloaded']) ? '1' : '0'; ?>"
                       data-module-update="<?php echo $module['update_available'] ? '1' : '0'; ?>"
                       data-module-installed-version="<?php echo PluginNextoolCompat::escape((string) ($module['installed_version'] ?? '')); ?>"
                       data-module-available-version="<?php echo PluginNextoolCompat::escape((string) ($module['available_version'] ?? '')); ?>"
                       data-module-tier="<?php echo $tier; ?>"
                       data-module-blocked="<?php echo !empty($module['blocked_reason']) ? '1' : '0'; ?>"
                       data-module-category="<?php echo PluginNextoolCompat::escape($moduleCategory); ?>"
                       data-module-downloads="<?php echo $dlCount; ?>"
                       <?php if ($screenshotUrl !== ''): ?>data-screenshot-url="<?php echo PluginNextoolCompat::escape($screenshotUrl); ?>"<?php endif; ?>>
                     <div class="card border <?php echo $borderClass; ?> h-100 position-relative">
                        <span class="nextool-badge-ribbon <?php echo $ribbonClass; ?>"><?php echo $ribbonLabel; ?></span>
                        <div class="card-body d-flex flex-column">
                           <div class="d-flex align-items-start gap-2 mb-2">
                              <i class="<?php echo PluginNextoolCompat::escape((string) $module['icon']); ?> fs-2x <?php echo $tierColor; ?> mt-1"></i>
                              <div class="flex-grow-1" style="min-width: 0;">
                                 <div class="d-flex align-items-baseline justify-content-between">
                                    <h5 class="card-title mb-0 <?php echo $tierColor; ?>"><?php
                                       if (!empty($module['website_url'])) {
                                          echo '<a href="' . PluginNextoolCompat::escape($module['website_url']) . '" target="_blank" rel="noopener" class="text-decoration-none ' . $tierColor . '">'
                                             . PluginNextoolCompat::escape($module['name']) . '</a>'
                                             . ' <i class="ti ti-external-link nextool-ext-icon"></i>';
                                       } else {
                                          echo PluginNextoolCompat::escape($module['name']);
                                       }
                                    ?></h5>
                                 </div>
                                 <?php
                                    $installedVersion = $module['installed_version'] ?? null;
                                    $availableVersion = $module['available_version'] ?? null;
                                    // Com atualização disponível, mostra "atual → nova" para deixar
                                    // claro qual versão será baixada (antes só mostrava a instalada).
                                    if (!empty($module['update_available']) && $installedVersion && $availableVersion
                                        && $installedVersion !== $availableVersion) {
                                       $versionLabel = 'v' . $installedVersion . ' → v' . $availableVersion;
                                    } elseif ($installedVersion) {
                                       $versionLabel = 'v' . $installedVersion;
                                    } elseif ($availableVersion) {
                                       $versionLabel = 'v' . $availableVersion;
                                    } else {
                                       $versionLabel = '';
                                    }
                                 ?>
                                 <small class="text-muted">
                                    <?php if ($versionLabel !== ''): ?><?php echo PluginNextoolCompat::escape($versionLabel); ?> · <?php endif; ?>
                                    <?php if (is_array($module['author']) && !empty($module['author']['url'])): ?>
                                       <a href="<?php echo PluginNextoolCompat::escape($module['author']['url']); ?>" target="_blank" rel="noopener" class="text-decoration-underline"><?php echo PluginNextoolCompat::escape($module['author']['name'] ?? ''); ?></a>
                                    <?php else: ?>
                                       <?php echo PluginNextoolCompat::escape(is_array($module['author']) ? ($module['author']['name'] ?? '') : $module['author']); ?>
                                    <?php endif; ?>
                                    <?php if ($dlCount > 0): ?>
                                       · <i class="ti ti-download" style="font-size: 0.85em;"></i> <?php echo number_format($dlCount, 0, '', '.'); ?>
                                    <?php else: ?>
                                       · <span class="text-info"><?php echo __('Novo', 'nextool'); ?></span>
                                    <?php endif; ?>
                                 </small>
                              </div>
                           </div>

                           <?php if (!empty($features)): ?>
                           <ul class="nextool-features list-unstyled small mb-2">
                              <?php foreach (array_slice($features, 0, 3) as $feat): ?>
                              <li><i class="ti ti-check text-success me-1"></i><?php echo PluginNextoolCompat::escape($feat); ?></li>
                              <?php endforeach; ?>
                           </ul>
                           <?php else: ?>
                           <p class="card-text text-muted small mb-2"><?php echo PluginNextoolCompat::escape($module['description']); ?></p>
                           <?php endif; ?>

                           <?php if (!empty($module['blocked_reason'])): ?>
                           <!-- Módulo bloqueado pelo guard de manifesto (#237): sem esta faixa o
                                bloqueio era invisível (card normal, motivo só no log) e o sintoma
                                para o admin era idêntico a "perdi as permissões". -->
                           <div class="alert alert-danger small p-2 mb-2">
                              <span class="badge bg-danger text-white me-1"><?php echo __('Bloqueado', 'nextool'); ?></span>
                              <?php echo PluginNextoolCompat::escape($module['blocked_reason']); ?>
                           </div>
                           <?php endif; ?>

                           <?php if (!empty($module['is_discontinued'])): ?>
                           <!-- Descontinuado (catálogo, 2026-10-14): o módulo saiu de linha e não recebe
                                atualizações nem versões para novos GLPI; o card fica para desativar/desinstalar. -->
                           <div class="alert alert-secondary small p-2 mb-2">
                              <span class="badge text-white bg-secondary me-1"><?php echo __('Descontinuado', 'nextool'); ?></span>
                              <?php echo __('Este módulo saiu de linha: não recebe atualizações nem versões para novas versões do GLPI.', 'nextool'); ?>
                           </div>
                           <?php elseif (!$module['catalog_is_enabled']): ?>
                           <div class="mb-2">
                              <span class="badge text-white bg-secondary"><?php echo __('Indisponível', 'nextool'); ?></span>
                           </div>
                           <?php endif; ?>

                           <div class="mt-auto pt-2">
                              <?php if ($module['is_paid'] && empty($module['can_download']) && empty($module['is_license_suspended']) && empty($module['is_discontinued'])): ?>
                              <div class="alert alert-warning small p-2 mb-2 d-flex align-items-center justify-content-between">
                                 <span><i class="ti ti-lock me-1"></i><?php echo __('Licença necessária para utilizar todos os recursos', 'nextool'); ?></span>
                              </div>
                              <?php endif; ?>
                              <div class="d-flex justify-content-between align-items-center">
                                 <?php echo $module['actions_html']; ?>
                              </div>
                           </div>
                        </div>
                     </div>
                  </div>
                  <?php endforeach; ?>
               </div>
               <div class="alert alert-secondary text-center mt-3 d-none" id="nextool-module-no-results">
                  <i class="ti ti-search-off me-2"></i>
                  <?php echo __('Nenhum módulo encontrado com os filtros selecionados.', 'nextool'); ?>
               </div>
            <?php endif; ?>
         </div>
      </div>
   </div>
<?php if (!$nextool_is_standalone): ?></div><?php endif; ?>
<?php endif; ?>
