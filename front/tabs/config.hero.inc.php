<?php
declare(strict_types=1);
/**
 * Hero da configuração (versão do NexTool e do GLPI, ações do ambiente e faixa de contato),
 * compartilhado entre contextos. Sem "Plano atual" desde 2026-10-08: a situação das licenças é
 * da guia Licenciamento. Releases e Termos de uso ficam no rodapé da guia Sobre.
 *
 * Contexto/variáveis esperadas:
 * - $heroNotice (string) aviso operacional (catálogo pendente, licença suspensa) ou ''
 * - $licenseStatusCode
 * - $isFreeTier
 *
 * Variáveis opcionais:
 * - $nextoolHeroWithMarginTop (bool) adiciona mt-3 no card
 * - $nextoolHeroDisableSync (bool) desabilita botão Sincronizar
 * - $nextoolHeroHideSync (bool) oculta botão Sincronizar
 * - $nextoolHeroForcetab (string) forcetab de retorno após sincronização
 * - $nextoolHeroShowCoreUpdate (bool) exibe botão para modal de atualização
 * - $nextoolCommLineText/Icon/Class (string) linha de estado de comunicação (#244,
 *   calculada em PluginNextoolConfigViewState::fromLicenseConfig)
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

$nextoolHeroWithMarginTop = !empty($nextoolHeroWithMarginTop);
$nextoolHeroDisableSync = !empty($nextoolHeroDisableSync);
$nextoolHeroHideSync = !empty($nextoolHeroHideSync);
$nextoolHeroForcetab = isset($nextoolHeroForcetab) ? trim((string) $nextoolHeroForcetab) : '';
$nextoolHeroShowCoreUpdate = !empty($nextoolHeroShowCoreUpdate);
// Vincular/desvincular exige o super-direito no servidor (ajax/account_action.php): sem ele o botão
// abriria um modal que só responde 403 (#314).
$nextoolHeroHideAccountLink = !empty($nextoolHeroHideAccountLink) || !PluginNextoolPermissionManager::canManageModules();
?>
<?php // Espaço igual em todas as abas (hero -> primeiro bloco e entre blocos = 1rem): todo .nextool-tab-card tem
      // margin-top 1rem (config.form.styles), e Módulos, Licenciamento, Novidades e Sobre ainda põem os blocos num
      // contêiner "d-flex flex-column gap-3", que somava outro 1rem. Dentro desse contêiner vale só o gap. ?>
<style>.gap-3 > .nextool-tab-card { margin-top: 0 !important; }</style>
<div class="card shadow-sm border-0 nextool-hero-card<?php echo $nextoolHeroWithMarginTop ? ' mt-3' : ''; ?>" style="background: linear-gradient(135deg, #4c1d95 0%, #7c3aed 40%, #14b8a6 100%);">
   <div class="card-body text-white">
      <div class="row g-3 align-items-start">
         <div class="col-12 col-lg-8">
            <h4 class="mb-1 d-flex align-items-baseline flex-wrap">
               <span><i class="ti ti-tool me-1"></i>NexTool Solutions</span>
               <span class="small fw-normal text-white-50 ms-2">v<?php echo PluginNextoolCompat::escape(PLUGIN_NEXTOOL_VERSION); ?> · GLPI <?php echo PluginNextoolCompat::escape(defined('GLPI_VERSION') ? (string) GLPI_VERSION : '-'); ?></span>
            </h4>
            <p class="mb-2">
               <?php if (trim((string) ($heroNotice ?? '')) !== ''): ?>
                  <?php if ($licenseStatusCode === 'SUSPENDED'): ?>
                     <strong style="color: #ff6b6b;"><?php echo PluginNextoolCompat::escape($heroNotice); ?></strong>
                  <?php else: ?>
                     <?php echo PluginNextoolCompat::escape($heroNotice); ?>
                  <?php endif; ?>
                  <br>
               <?php endif; ?>
               <?php if (!empty($nextoolCommLineText)): ?>
                  <span class="small <?php echo isset($nextoolCommLineClass) ? $nextoolCommLineClass : 'text-white-50'; ?>" id="nextool-comm-state-line">
                     <i class="ti <?php echo isset($nextoolCommLineIcon) ? $nextoolCommLineIcon : 'ti-plug'; ?>"></i>
                     <?php echo PluginNextoolCompat::escape($nextoolCommLineText); ?>
                  </span>
                  <br>
               <?php endif; ?>
               <span class="small text-warning fw-semibold">
                  <i class="ti ti-bolt"></i>
                  <?php echo __('Desbloqueie módulos pagos, integrações avançadas e automações sob demanda.', 'nextool'); ?>
               </span>
               <br>
               <span class="small text-info fw-semibold">
                  <i class="ti ti-plug-connected"></i>
                  <?php echo __('Precisa de um módulo específico ou integração personalizada?', 'nextool'); ?>
               </span>
               <br>
               <span class="small text-licensing-hero fw-semibold">
                  <i class="ti ti-lifebuoy"></i>
                  <?php echo __('Licenças com suporte oficial, atualizações contínuas e acompanhamento técnico.', 'nextool'); ?>
               </span>
            </p>
            <?php if ($licenseStatusCode === 'CANCELLED' && !$isFreeTier): ?>
               <div class="alert alert-danger mt-3 mb-0">
                  <i class="ti ti-ban me-2"></i>
                  <?php echo __('Licença cancelada: o acesso aos módulos licenciados está temporariamente bloqueado até a regularização com o suporte NexTool.', 'nextool'); ?>
               </div>
            <?php endif; ?>
         </div>
         <div class="col-12 col-lg-4">
            <div class="nextool-hero-actions d-flex flex-wrap justify-content-lg-end gap-2">
            <?php if ($nextoolHeroShowCoreUpdate): ?>
               <button type="button" class="btn btn-light fw-semibold"
                  data-bs-toggle="modal" data-bs-target="#nextool-core-update-modal">
                  <i class="ti ti-cloud-up me-1"></i>
                  <?php echo __('Atualização Disponível', 'nextool'); ?>
               </button>
            <?php endif; ?>
            <?php if (!$nextoolHeroHideSync): ?>
               <button type="button"
                       class="btn btn-hero-validate fw-semibold"
                       onclick="nextoolValidateLicense(this);"
                       data-nextool-forcetab="<?php echo PluginNextoolCompat::escape($nextoolHeroForcetab); ?>"
                       <?php echo $nextoolHeroDisableSync ? ' disabled' : ''; ?>>
                  <i class="ti ti-refresh me-1"></i>
                  <?php echo __('Sincronizar', 'nextool'); ?>
               </button>
            <?php endif; ?>
            <?php if (empty($nextoolHeroHideAccountLink)): ?>
               <button type="button"
                       class="btn btn-light fw-semibold"
                       data-bs-toggle="modal" data-bs-target="#nextool-account-link-modal"
                       onclick="nextoolRefreshLinkStatus();">
                  <i class="ti <?php echo !empty($accountLinked) ? 'ti-user-cog' : 'ti-user-check'; ?> me-1"></i>
                  <?php echo !empty($accountLinked) ? __('Conta', 'nextool') : __('Vincular conta', 'nextool'); ?>
               </button>
            <?php endif; ?>
            </div>
            <?php // Versão nova bloqueada por requisito do servidor (#285): informa em vez de silenciar. ?>
            <?php if (!empty($nextoolHeroCoreUpdateBlocked)): ?>
               <div class="small mt-2 text-lg-end" id="nextool-hero-core-update-blocked">
                  <i class="ti ti-alert-triangle me-1"></i><?php echo PluginNextoolCompat::escape($nextoolHeroCoreUpdateBlocked); ?>
               </div>
            <?php endif; ?>
         </div>
      </div>
      <?php // Faixa de contato (2026-10-09): os botões da guia Sobre subiram para o hero, visível em todas as guias. ?>
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mt-3 pt-3" style="border-top: 1px solid rgba(255, 255, 255, .25);">
         <div>
            <div class="fw-semibold"><i class="ti ti-message-circle me-1"></i><?php echo __('Fale com a NexTool', 'nextool'); ?></div>
            <div class="small text-white-50"><?php echo __('Descreva o seu cenário e retornamos com próximos passos.', 'nextool'); ?></div>
         </div>
         <div class="d-flex flex-wrap gap-2">
            <?php // Suporte (2026-10-09): abre o popup renderizado na página principal (front/support.modal.inc.php). ?>
            <?php if (PluginNextoolPermissionManager::canBase(PluginNextoolPermissionManager::BASE_SEND_CONTACT)): ?>
            <button type="button" class="btn btn-light btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#nextool-support-modal"><i class="ti ti-lifebuoy me-1"></i><?php echo __('Suporte', 'nextool'); ?></button>
            <?php endif; ?>
            <a href="<?php echo PluginNextoolCompat::escape(PluginNextoolContact::whatsappUrl('Olá, gostaria de falar sobre os produtos da Nextools.')); ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm"><i class="ti ti-brand-whatsapp me-1"></i><?php echo __('WhatsApp', 'nextool'); ?></a>
            <a href="<?php echo PluginNextoolCompat::escape(NEXTOOL_BOOKING_URL); ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm"><i class="ti ti-calendar-event me-1"></i><?php echo __('Agendar uma conversa', 'nextool'); ?></a>
            <a href="<?php echo PluginNextoolCompat::escape(NEXTOOL_SITE_URL); ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm"><i class="ti ti-world me-1"></i><?php echo __('Site', 'nextool'); ?></a>
            <?php
               // Blog no idioma do usuário (mesmo prefixo do site que a antiga guia Novidades usava) + UTM do hero.
               $nextoolHeroLang = strtolower((string) ($_SESSION['glpilanguage'] ?? ''));
               $nextoolHeroBlogPrefix = $nextoolHeroLang === 'pt_pt' ? '/pt-pt'
                  : (in_array(substr($nextoolHeroLang, 0, 2), ['en', 'es', 'fr', 'it'], true) ? '/' . substr($nextoolHeroLang, 0, 2) : '');
               $nextoolHeroBlogUrl = rtrim(NEXTOOL_SITE_URL, '/') . $nextoolHeroBlogPrefix . '/blog?' . http_build_query([
                  'utm_source' => 'glpi', 'utm_medium' => 'nextool-base', 'utm_campaign' => 'hero', 'utm_content' => 'blog',
               ]);
            ?>
            <a href="<?php echo PluginNextoolCompat::escape($nextoolHeroBlogUrl); ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm" id="nextool-hero-blog"><i class="ti ti-news me-1"></i><?php echo __('Blog', 'nextool'); ?></a>
            <a href="<?php echo PluginNextoolCompat::escape(NEXTOOL_AUTHOR_URL); ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm"><i class="ti ti-brand-linkedin me-1"></i>LinkedIn</a>
         </div>
      </div>
   </div>
</div>
<?php if (empty($GLOBALS['nextool_core_update_modal_rendered'])): ?>
<?php $GLOBALS['nextool_core_update_modal_rendered'] = true; ?>
<div class="modal fade" id="nextool-core-update-modal" tabindex="-1" aria-hidden="true">
   <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
         <div class="modal-header">
            <h5 class="modal-title"><i class="ti ti-cloud-up me-2"></i><?php echo __('Atualização do NexTool', 'nextool'); ?></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
         </div>
         <div class="modal-body">
            <div class="d-flex justify-content-between mb-3">
               <span class="fw-semibold"><?php echo __('Versão atual:', 'nextool'); ?> <span id="nextool-modal-current-version">-</span></span>
               <span class="fw-semibold"><?php echo __('Nova versão:', 'nextool'); ?> <span id="nextool-modal-target-version">-</span></span>
            </div>

            <div class="list-group list-group-flush mb-3">
               <div class="list-group-item d-flex align-items-center" id="nextool-modal-step-1">
                  <span class="badge bg-secondary text-white rounded-pill me-2" id="nextool-modal-step-1-badge">1</span>
                  <?php echo __('Verificação', 'nextool'); ?>
                  <span class="ms-auto" id="nextool-modal-step-1-status"></span>
               </div>
               <div class="list-group-item d-flex align-items-center" id="nextool-modal-step-2">
                  <span class="badge bg-secondary text-white rounded-pill me-2" id="nextool-modal-step-2-badge">2</span>
                  <?php echo __('Download', 'nextool'); ?>
                  <span class="ms-auto" id="nextool-modal-step-2-status"></span>
               </div>
               <div class="list-group-item d-flex align-items-center" id="nextool-modal-step-3">
                  <span class="badge bg-secondary text-white rounded-pill me-2" id="nextool-modal-step-3-badge">3</span>
                  <?php echo __('Aplicar', 'nextool'); ?>
                  <span class="ms-auto" id="nextool-modal-step-3-status"></span>
               </div>
            </div>

            <div class="alert d-none mb-2" role="alert" id="nextool-modal-alert"></div>
            <div class="d-none mb-2" id="nextool-modal-permission-detail">
               <p class="text-muted mb-1"><?php echo __('A atualização do core exige escrita no diretório de plugins do GLPI.', 'nextool'); ?></p>
               <p class="fw-semibold mb-0"><?php echo __('Ajuste as permissões do host e tente novamente.', 'nextool'); ?></p>
               <p class="text-danger small mb-0"><?php echo __('Conceder permissão de escrita para o usuário do servidor web (Apache/Nginx/IIS) na pasta de plugins do GLPI, incluindo o diretório nextool.', 'nextool'); ?></p>
            </div>
            <div class="d-none mb-2" id="nextool-modal-confirm-apply" data-confirm-word="<?php echo PluginNextoolCompat::escape(__('confirmo', 'nextool')); ?>">
               <label for="nextool-modal-confirm-apply-input" class="form-label">
                  <?php echo sprintf(__('Para continuar, digite %s', 'nextool'), '<strong>' . __('confirmo', 'nextool') . '</strong>'); ?>
               </label>
               <input type="text" class="form-control" id="nextool-modal-confirm-apply-input" autocomplete="off" spellcheck="false" placeholder="<?php echo PluginNextoolCompat::escape(__('confirmo', 'nextool')); ?>">
               <div class="form-text">
                  <?php echo sprintf(__('Digite exatamente "%s" para habilitar a aplicação da atualização.', 'nextool'), __('confirmo', 'nextool')); ?>
               </div>
            </div>
            <div class="d-none mb-2" id="nextool-modal-confirm-major">
               <div class="alert alert-warning mb-2" id="nextool-modal-confirm-major-text"></div>
               <label class="form-check mb-0">
                  <input class="form-check-input" type="checkbox" id="nextool-modal-confirm-major-input">
                  <span class="form-check-label">
                     <?php echo __('Entendi: esses módulos ficarão bloqueados se este GLPI for migrado para a nova versão. Quero continuar com a atualização do NexTool.', 'nextool'); ?>
                  </span>
               </label>
            </div>
         </div>
         <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('Cancelar', 'nextool'); ?></button>
            <button type="button" class="btn btn-primary" id="nextool-modal-action-btn">
               <i class="ti ti-player-play me-1"></i><?php echo __('Iniciar atualização', 'nextool'); ?>
            </button>
         </div>
      </div>
   </div>
</div>
<?php endif; ?>
<?php if (empty($GLOBALS['nextool_account_link_modal_rendered'])): ?>
<?php $GLOBALS['nextool_account_link_modal_rendered'] = true; ?>
<div class="modal fade" id="nextool-account-link-modal" tabindex="-1" aria-hidden="true">
   <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
         <div class="modal-header">
            <h5 class="modal-title"><i class="ti ti-user-check me-2"></i><?php echo __('Vincular conta NexTool', 'nextool'); ?></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
         </div>
         <div class="modal-body">
            <?php // Um texto por estado: o JS (nextoolRefreshLinkStatus) mostra o certo depois de consultar o vínculo. ?>
            <p class="text-muted small" id="nextool-account-link-intro-unlinked">
               <?php echo __('Vincule este ambiente a uma conta no nosso site para continuar baixando módulos gratuitos. Gere um código abaixo e confirme o vínculo no portal (já logado) ou informe o código manualmente.', 'nextool'); ?>
            </p>
            <p class="text-muted small d-none" id="nextool-account-link-intro-linked">
               <?php echo __('Este ambiente está vinculado à sua conta NexTool e baixa os módulos gratuitos e os licenciados nela. Use "Ir ao painel" para acompanhar a conta no portal ou "Desvincular" para trocar de conta.', 'nextool'); ?>
            </p>

            <div id="nextool-account-link-status" class="alert alert-secondary d-flex align-items-center mb-3">
               <span class="spinner-border spinner-border-sm me-2" role="status"></span>
               <span><?php echo __('Verificando vínculo...', 'nextool'); ?></span>
            </div>

            <div id="nextool-account-link-code-box" class="d-none">
               <label class="form-label fw-semibold"><?php echo __('Seu código de vínculo', 'nextool'); ?></label>
               <div class="input-group mb-2">
                  <input type="text" class="form-control form-control-lg text-center fw-bold" id="nextool-account-link-code" readonly style="letter-spacing:2px;">
                  <button class="btn btn-outline-secondary" type="button" onclick="nextoolCopyLinkCode(this);">
                     <i class="ti ti-copy"></i>
                  </button>
               </div>
               <div class="form-text mb-2" id="nextool-account-link-expires"></div>
               <a href="#" target="_blank" rel="noopener" class="btn btn-primary w-100" id="nextool-account-link-portal-btn">
                  <i class="ti ti-external-link me-1"></i><?php echo __('Abrir portal e confirmar', 'nextool'); ?>
               </a>
               <p class="text-muted small mt-2 mb-0">
                  <?php echo __('Ou acesse o portal manualmente e informe o código acima.', 'nextool'); ?>
               </p>
            </div>

            <div class="alert d-none mt-2" role="alert" id="nextool-account-link-alert"></div>
         </div>
         <div class="modal-footer">
            <button type="button" class="btn btn-outline-danger d-none" id="nextool-account-link-unlink-btn" onclick="nextoolUnlinkAccount(this);">
               <i class="ti ti-unlink me-1"></i><?php echo __('Desvincular', 'nextool'); ?>
            </button>
            <a href="https://app.nextoolsolutions.com/painel/plugin-nextool" target="_blank" rel="noopener" class="btn btn-outline-primary d-none" id="nextool-account-link-portal-go-btn">
               <i class="ti ti-external-link me-1"></i><?php echo __('Ir ao painel', 'nextool'); ?>
            </a>
            <button type="button" class="btn btn-primary" id="nextool-account-link-generate-btn" onclick="nextoolGenerateLinkCode(this);">
               <i class="ti ti-key me-1"></i><?php echo __('Gerar código', 'nextool'); ?>
            </button>
         </div>

         <?php // View celebrativa: aparece SÓ no momento em que o vínculo é confirmado (esconde
               // header/body/footer normais). Resetada em nextoolRefreshLinkStatus() a cada abertura. ?>
         <div id="nextool-account-link-success" class="d-none">
            <div class="text-center text-white p-4"
                 style="background:linear-gradient(135deg,#2fb344,#1a7a35);border-top-left-radius:var(--bs-modal-inner-border-radius,.5rem);border-top-right-radius:var(--bs-modal-inner-border-radius,.5rem);">
               <div class="mx-auto mb-2 d-flex align-items-center justify-content-center rounded-circle"
                    style="width:64px;height:64px;background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.35);">
                  <i class="ti ti-check" style="font-size:32px;"></i>
               </div>
               <h4 class="mb-1 text-white fw-bold"><?php echo __('Vínculo concluído!', 'nextool'); ?></h4>
               <div class="small opacity-75"><?php echo __('Ambiente conectado à sua conta NexTool.', 'nextool'); ?></div>
            </div>
            <div class="p-4 text-center">
               <p class="text-muted small mb-3">
                  <?php echo __('Este ambiente já pode baixar os módulos gratuitos e os que estão licenciados na sua conta. Recarregue a página para atualizar a lista.', 'nextool'); ?>
               </p>
               <button type="button" class="btn btn-success w-100" onclick="window.location.reload();">
                  <i class="ti ti-refresh me-1"></i><?php echo __('Recarregar agora', 'nextool'); ?>
               </button>
               <button type="button" class="btn btn-link btn-sm text-muted mt-2" data-bs-dismiss="modal"><?php echo __('Fechar', 'nextool'); ?></button>
            </div>
         </div>
      </div>
   </div>
</div>
<?php endif; ?>
