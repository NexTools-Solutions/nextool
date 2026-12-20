<?php
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Módulos pela API v2 (consultar, ativar e desativar)
 * -------------------------------------------------------------------------
 *   GET  /api.php/v2.3/Nextool/nextool/Module                  estado dos módulos do catálogo local
 *   GET  /api.php/v2.3/Nextool/nextool/Module/{key}            estado de um módulo
 *   POST /api.php/v2.3/Nextool/nextool/Module/{key}/Enable     ativa um módulo instalado
 *   POST /api.php/v2.3/Nextool/nextool/Module/{key}/Disable    desativa um módulo
 *
 * Para testes automatizados e agentes de IA, sem passar pela tela. "nextool" ocupa o lugar da chave de módulo
 * (a base), para seguir o padrão /Nextool/<chave>/ das rotas de módulo: o catálogo /Nextool/Contract lista estas
 * rotas e as tools do MCP as alcançam sem mudança.
 *
 * Mesma regra da tela (decisão do owner, 18/12/2026: sem trava extra de configuração):
 *  - consultar exige ver o catálogo (PermissionManager::canViewCatalog);
 *  - ativar/desativar exige o bit "Ativar / Desativar" do módulo (canRunModuleAction), e o
 *    PluginNextoolModuleManager faz o resto (instalado, dependências, licença, caches, crons, hooks, log);
 *  - o log grava a origem module_enable_api / module_disable_api.
 * Ativar o que já está ativo (ou desativar o inativo) responde 200 com changed=false: o chamador automatizado
 * repete sem tratar erro. Desinstalar, apagar dados, instalar e atualizar ficam só na tela.
 *
 * Controller da BASE: fora do portão por módulo (PluginNextoolApiGuardMiddleware); as conferências estão aqui.
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

// GLPI 10 não tem a API v2: a classe-mãe não existe e a declaração abaixo seria fatal.
if (!class_exists(\Glpi\Api\HL\Controller\AbstractController::class) || !class_exists('PluginNextoolApiController')) {
   return;
}

use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\RouteVersion;
use Glpi\Http\Request;
use Glpi\Http\Response;

#[Route(path: '/Nextool/nextool', tags: ['NexTool Modules'])]
final class PluginNextoolApiModuleController extends PluginNextoolApiController {

   /** Chave de módulo nas rotas: a mesma regra da tela. */
   private const KEY_PATTERN = '[a-z0-9_]+';


   #[Route(path: '/Module', methods: ['GET'])]
   #[RouteVersion(introduced: '2.3')]
   #[PluginNextoolApiRight(bits: [PluginNextoolPermissionManager::BASE_VIEW_CATALOG], kind: PluginNextoolApiRight::KIND_ADMIN)]
   #[Doc\Route(
      description: 'Lists the NexTool modules of this GLPI with their state: installed, enabled, installed and available version, '
         . 'whether an update is available, billing tier, license, compatibility with this GLPI and whether the user can enable or disable it.',
      parameters: [
         new Doc\Parameter(name: 'installed', schema: new Doc\Schema(Doc\Schema::TYPE_BOOLEAN), description: 'Only installed (true) or not installed (false) modules'),
         new Doc\Parameter(name: 'enabled', schema: new Doc\Schema(Doc\Schema::TYPE_BOOLEAN), description: 'Only enabled (true) or disabled (false) modules'),
         new Doc\Parameter(name: 'update_available', schema: new Doc\Schema(Doc\Schema::TYPE_BOOLEAN), description: 'Only installed modules with a newer version available'),
      ],
      responses: [
         new Doc\Response(new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
            'total'   => new Doc\Schema(Doc\Schema::TYPE_INTEGER),
            'modules' => new Doc\Schema(type: Doc\Schema::TYPE_ARRAY, items: new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
               'key'               => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'name'              => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'installed'         => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'enabled'           => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'version'           => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'available_version' => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'update_available'  => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'billing_tier'      => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'licensed'          => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'glpi_compatible'   => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'discontinued'      => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'can_toggle'        => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            ])),
         ]), 'Modules and their state'),
      ]
   )]
   public function listModules(Request $request): Response {
      return $this->handle($request, function () use ($request): Response {
         if (!PluginNextoolPermissionManager::canViewCatalog()) {
            return $this->denied(__('Você não tem permissão para ver os módulos do NexTool.', 'nextool'));
         }
         $filters = [];
         foreach (['installed', 'enabled', 'update_available'] as $name) {
            if ($request->hasParameter($name)) {
               $value = filter_var($request->getParameter($name), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
               if ($value === null) {
                  return $this->error(self::ERROR_INVALID_PARAMETER, sprintf('Invalid parameter: %s (use true or false).', $name), 400);
               }
               $filters[$name] = $value;
            }
         }
         $modules = [];
         foreach (self::rows() as $row) {
            $state = self::state($row);
            foreach ($filters as $name => $value) {
               if ($state[$name] !== $value) {
                  continue 2;
               }
            }
            $modules[] = $state;
         }
         return $this->json(['total' => count($modules), 'modules' => $modules]);
      });
   }

   #[Route(path: '/Module/{key}', methods: ['GET'], requirements: ['key' => self::KEY_PATTERN])]
   #[RouteVersion(introduced: '2.3')]
   #[PluginNextoolApiRight(bits: [PluginNextoolPermissionManager::BASE_VIEW_CATALOG], kind: PluginNextoolApiRight::KIND_ADMIN)]
   #[Doc\Route(
      description: 'State of one NexTool module: installed, enabled, versions, update, license, compatibility and whether the user can enable or disable it.',
      parameters: [
         new Doc\Parameter(name: 'key', schema: new Doc\Schema(Doc\Schema::TYPE_STRING), description: 'Module key, e.g. smartassign', location: Doc\Parameter::LOCATION_PATH),
      ],
      responses: [
         new Doc\Response(new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
            'key'               => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'name'              => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'installed'         => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'enabled'           => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'version'           => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'available_version' => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'update_available'  => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'billing_tier'      => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'licensed'          => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'glpi_compatible'   => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'discontinued'      => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'can_toggle'        => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
         ]), 'Module state'),
      ]
   )]
   public function getModuleState(Request $request): Response {
      return $this->handle($request, function () use ($request): Response {
         if (!PluginNextoolPermissionManager::canViewCatalog()) {
            return $this->denied(__('Você não tem permissão para ver os módulos do NexTool.', 'nextool'));
         }
         $row = self::rows((string) $request->getAttribute('key'))[0] ?? null;
         return $row === null ? $this->notFound() : $this->json(self::state($row));
      });
   }

   #[Route(path: '/Module/{key}/Enable', methods: ['POST'], requirements: ['key' => self::KEY_PATTERN])]
   #[RouteVersion(introduced: '2.3')]
   #[PluginNextoolApiRight(bits: [PluginNextoolPermissionManager::TOGGLE], kind: PluginNextoolApiRight::KIND_ADMIN)]
   #[Doc\Route(
      description: 'Enables an installed NexTool module, with the same checks as the Enable button (dependencies, license of paid modules). '
         . 'Enabling a module that is already enabled answers 200 with changed=false.',
      parameters: [
         new Doc\Parameter(name: 'key', schema: new Doc\Schema(Doc\Schema::TYPE_STRING), description: 'Module key, e.g. smartassign', location: Doc\Parameter::LOCATION_PATH),
      ],
      responses: [
         new Doc\Response(new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
            'changed' => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'message' => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'module'  => new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
               'key'               => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'name'              => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'installed'         => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'enabled'           => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'version'           => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'available_version' => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'update_available'  => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'billing_tier'      => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'licensed'          => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'glpi_compatible'   => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'discontinued'      => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'can_toggle'        => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            ]),
         ]), 'Result and the module state after it'),
      ]
   )]
   public function enable(Request $request): Response {
      return $this->handle($request, fn(): Response => $this->toggle((string) $request->getAttribute('key'), true));
   }

   #[Route(path: '/Module/{key}/Disable', methods: ['POST'], requirements: ['key' => self::KEY_PATTERN])]
   #[RouteVersion(introduced: '2.3')]
   #[PluginNextoolApiRight(bits: [PluginNextoolPermissionManager::TOGGLE], kind: PluginNextoolApiRight::KIND_ADMIN)]
   #[Doc\Route(
      description: 'Disables a NexTool module, with the same effects as the Disable button (its menus, routes and automatic actions stop; data is kept). '
         . 'Disabling a module that is already disabled answers 200 with changed=false.',
      parameters: [
         new Doc\Parameter(name: 'key', schema: new Doc\Schema(Doc\Schema::TYPE_STRING), description: 'Module key, e.g. smartassign', location: Doc\Parameter::LOCATION_PATH),
      ],
      responses: [
         new Doc\Response(new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
            'changed' => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            'message' => new Doc\Schema(Doc\Schema::TYPE_STRING),
            'module'  => new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
               'key'               => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'name'              => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'installed'         => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'enabled'           => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'version'           => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'available_version' => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'update_available'  => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'billing_tier'      => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'licensed'          => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'glpi_compatible'   => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'discontinued'      => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'can_toggle'        => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
            ]),
         ]), 'Result and the module state after it'),
      ]
   )]
   public function disable(Request $request): Response {
      return $this->handle($request, fn(): Response => $this->toggle((string) $request->getAttribute('key'), false));
   }


   private function toggle(string $key, bool $enable): Response {
      $row = self::rows($key)[0] ?? null;
      if ($row === null) {
         return $this->notFound();
      }
      if (!PluginNextoolPermissionManager::canRunModuleAction($enable ? 'enable' : 'disable', $key)) {
         return $this->denied(__('Você não tem permissão para ativar ou desativar este módulo.', 'nextool'));
      }
      if (!$enable && self::isOwnConnection($key)) {
         return $this->error(
            self::ERROR_INVALID_PARAMETER,
            __('Esta conexão é do próprio módulo que você quer desativar: a desativação a encerraria no meio da conversa. Desative pela tela do NexTool.', 'nextool'),
            409
         );
      }

      $state = self::state($row);
      if ($state['enabled'] === $enable) {
         return $this->json([
            'changed' => false,
            'message' => $enable ? __('Módulo já está ativo', 'nextool') : __('Módulo já está inativo', 'nextool'),
            'module'  => $state,
         ]);
      }

      $manager = PluginNextoolModuleManager::getInstance();
      $result = $enable
         ? $manager->enableModule($key, ['channel' => 'api'])
         : $manager->disableModule($key, ['channel' => 'api']);
      $after = self::rows($key)[0] ?? $row;
      if (empty($result['success'])) {
         // Recusa da regra de negócio (não instalado, dependências, licença): o estado não mudou.
         return $this->error(self::ERROR_INVALID_PARAMETER, (string) ($result['message'] ?? ''), 409);
      }
      return $this->json([
         'changed' => true,
         'message' => (string) ($result['message'] ?? ''),
         'module'  => self::state($after),
      ]);
   }

   /**
    * A conexão desta requisição é a que o próprio módulo fornece? Hoje só o MCP Connect fornece conexão (cliente
    * OAuth "NexTool MCP Connect"): desativá-lo por ela derrubaria o assistente no meio da conversa.
    */
   private static function isOwnConnection(string $key): bool {
      if ($key !== 'mcpconnect' || !class_exists('PluginNextoolMcpconnectProfileMiddleware')
         || !method_exists('PluginNextoolMcpconnectProfileMiddleware', 'moduleClientId')) {
         return false;
      }
      try {
         $client = \Glpi\Api\HL\Router::getInstance()->getCurrentClient();
         $mine = PluginNextoolMcpconnectProfileMiddleware::moduleClientId();
         return $mine !== '' && is_array($client) && hash_equals($mine, (string) ($client['client_id'] ?? ''));
      } catch (Throwable $e) {
         return false;
      }
   }

   /**
    * Linhas do catálogo local (glpi_plugin_nextool_main_modules), todas ou a de uma chave.
    *
    * @return array<int, array<string, mixed>>
    */
   private static function rows(?string $key = null): array {
      global $DB;
      $criteria = [
         'SELECT' => ['module_key', 'name', 'version', 'available_version', 'compat_glpi_majors', 'is_installed',
            'is_enabled', 'is_discontinued', 'billing_tier'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
         'ORDER'  => 'module_key',
      ];
      if ($key !== null) {
         $criteria['WHERE'] = ['module_key' => $key];
      }
      return iterator_to_array($DB->request($criteria), false);
   }

   /** @param array<string, mixed> $row */
   private static function state(array $row): array {
      $key = (string) $row['module_key'];
      $installed = (int) $row['is_installed'] === 1;
      $version = $installed && (string) ($row['version'] ?? '') !== '' ? (string) $row['version'] : null;
      $available = (string) ($row['available_version'] ?? '') !== '' ? (string) $row['available_version'] : null;
      $majors = array_filter(array_map('trim', explode(',', (string) ($row['compat_glpi_majors'] ?? ''))));
      $tier = strtoupper((string) ($row['billing_tier'] ?? '')) ?: 'FREE';

      $licensed = $tier === 'FREE';
      if (!$licensed) {
         try {
            $licensed = PluginNextoolModuleManager::getInstance()->isLicensedToEnable($key);
         } catch (Throwable $e) {
            $licensed = false;
         }
      }

      return [
         'key'               => $key,
         'name'              => (string) ($row['name'] ?? $key),
         'installed'         => $installed,
         'enabled'           => $installed && (int) $row['is_enabled'] === 1,
         'version'           => $version,
         'available_version' => $available,
         'update_available'  => $version !== null && $available !== null && version_compare($available, $version, '>'),
         'billing_tier'      => $tier,
         'licensed'          => $licensed,
         // Sem a lista no catálogo, o módulo não declarou restrição: não é motivo para dizer que não roda.
         'glpi_compatible'   => $majors === [] || in_array((string) PluginNextoolCompat::glpiMajor(), $majors, true),
         'discontinued'      => (int) ($row['is_discontinued'] ?? 0) === 1,
         'can_toggle'        => PluginNextoolPermissionManager::canToggleModule($key),
      ];
   }

   /** Alguém com este perfil pode ativar ou desativar algum módulo? (para o `callable` do catálogo) */
   public static function canToggleAny(): bool {
      foreach (self::rows() as $row) {
         if ((int) $row['is_installed'] === 1 && PluginNextoolPermissionManager::canToggleModule((string) $row['module_key'])) {
            return true;
         }
      }
      return false;
   }
}
