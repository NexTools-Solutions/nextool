<?php
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Catálogo das rotas de API dos módulos (API v2 do GLPI 11+)
 * -------------------------------------------------------------------------
 *   GET /api.php/v2.3/Nextool/Contract     rotas dos módulos ativos que o usuário pode chamar agora
 *
 * É o PluginNextoolApiService::describe() por HTTP: o mesmo descritor que o assistente de IA em
 * processo (NexChat) usa, com o efeito de cada rota (read/write), os parâmetros e os campos de dado
 * pessoal (x-pii). Serve a clientes externos de IA (pacote mcp-glpi, tools glpi_v2_*_nextool_*), que
 * precisam saber o que podem chamar e o que exige confirmação, o que o OpenAPI do GLPI não diz.
 *
 * Controller da BASE: registrado quando há ao menos um controller de módulo. Fica fora do portão por
 * módulo (PluginNextoolApiGuardMiddleware): só descreve, e cada rota listada passa pelo portão quando
 * chamada. A conferência de quem pode chamar (módulo ativo, licença, direito) é a do próprio portão,
 * por rota (PluginNextoolApiGuard::check em describe()).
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

#[Route(path: '/Nextool/Contract', tags: ['NexTool API'])]
final class PluginNextoolApiContractController extends PluginNextoolApiController {

   /** Chave com que as rotas da própria base (/Nextool/nextool/...) aparecem no catálogo. */
   public const BASE_KEY = 'nextool';

   /**
    * Rotas da base que seguem o padrão /Nextool/<chave>/ (hoje os módulos: consultar, ativar, desativar). Fora do
    * portão por módulo, então o `callable` vem das conferências do próprio controller.
    *
    * @return array<int, array<string, mixed>>
    */
   private static function baseRoutes(bool $onlyCallable): array {
      if (!class_exists('PluginNextoolApiModuleController')) {
         return [];
      }
      $canRead = PluginNextoolPermissionManager::canViewCatalog();
      $canToggle = PluginNextoolApiModuleController::canToggleAny();
      $out = [];
      foreach (PluginNextoolApiContract::describe('PluginNextoolApiModuleController', self::BASE_KEY) as $route) {
         $route['callable'] = $route['effect'] === PluginNextoolApiRight::EFFECT_READ ? $canRead : $canToggle;
         if (!$onlyCallable || $route['callable']) {
            $out[] = $route;
         }
      }
      return $out;
   }

   #[Route(path: '', methods: ['GET'])]
   #[RouteVersion(introduced: '2.3')]
   #[Doc\Route(
      description: 'Lists the API routes of the active NexTool modules that the current user can call now (module active, license, rights), '
         . 'with the effect of each one (read or write), the kind of right it needs (use = everyday work, admin = module configuration), its parameters and the response fields that hold personal data.',
      parameters: [
         new Doc\Parameter(name: 'module', schema: new Doc\Schema(Doc\Schema::TYPE_STRING), description: 'Only routes of this module key'),
         new Doc\Parameter(name: 'include_unavailable', schema: new Doc\Schema(Doc\Schema::TYPE_BOOLEAN), description: 'Also list the routes the user cannot call now, with callable=false'),
         new Doc\Parameter(name: 'include_response', schema: new Doc\Schema(Doc\Schema::TYPE_BOOLEAN), description: 'Add the JSON schema of each successful response'),
      ],
      responses: [
         new Doc\Response(new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
            'contract_version' => new Doc\Schema(Doc\Schema::TYPE_INTEGER),
            'routes'           => new Doc\Schema(type: Doc\Schema::TYPE_ARRAY, items: new Doc\Schema(type: Doc\Schema::TYPE_OBJECT, properties: [
               'operation'    => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'module'       => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'methods'      => new Doc\Schema(type: Doc\Schema::TYPE_ARRAY, items: new Doc\Schema(Doc\Schema::TYPE_STRING)),
               'path'         => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'requirements' => new Doc\Schema(Doc\Schema::TYPE_OBJECT),
               'effect'       => new Doc\Schema(Doc\Schema::TYPE_STRING, enum: [PluginNextoolApiRight::EFFECT_READ, PluginNextoolApiRight::EFFECT_WRITE]),
               'right_kind'   => new Doc\Schema(Doc\Schema::TYPE_STRING, enum: [PluginNextoolApiRight::KIND_USE, PluginNextoolApiRight::KIND_ADMIN]),
               'description'  => new Doc\Schema(Doc\Schema::TYPE_STRING),
               'parameters'   => new Doc\Schema(type: Doc\Schema::TYPE_ARRAY, items: new Doc\Schema(Doc\Schema::TYPE_OBJECT)),
               'pii_fields'   => new Doc\Schema(type: Doc\Schema::TYPE_ARRAY, items: new Doc\Schema(Doc\Schema::TYPE_STRING)),
               'callable'     => new Doc\Schema(Doc\Schema::TYPE_BOOLEAN),
               'response'     => new Doc\Schema(Doc\Schema::TYPE_OBJECT),
            ])),
         ]), 'Route descriptors'),
      ]
   )]
   public function catalog(Request $request): Response {
      return $this->handle($request, function () use ($request): Response {
         $module = $request->hasParameter('module') ? strtolower(trim((string) $request->getParameter('module'))) : '';
         if ($module !== '' && preg_match('/^[a-z0-9_]+$/', $module) !== 1) {
            return $this->error(self::ERROR_INVALID_PARAMETER, 'Invalid module key.', 400);
         }
         $flag = static fn(string $name): bool => $request->hasParameter($name)
            && filter_var($request->getParameter($name), FILTER_VALIDATE_BOOLEAN);
         $withResponse = $flag('include_response');

         $routes = [];
         $described = PluginNextoolApiService::describe($module !== '' ? $module : null, !$flag('include_unavailable'));
         if ($module === '' || $module === self::BASE_KEY) {
            $described = array_merge($described, self::baseRoutes(!$flag('include_unavailable')));
         }
         foreach ($described as $route) {
            // Só o tipo do direito (use = trabalho do dia a dia, admin = configuração do módulo): o cliente de IA
            // separa as duas coisas, e o MCP só deixa o preset padrão executar rota de uso. Os bits ficam de fora.
            // Rota sem atributo de direito conta como admin (fail-closed).
            $route['right_kind'] = ($route['right']['kind'] ?? '') === PluginNextoolApiRight::KIND_USE
               ? PluginNextoolApiRight::KIND_USE : PluginNextoolApiRight::KIND_ADMIN;
            unset($route['right']);
            if (!$withResponse) {
               unset($route['response']);
            }
            $routes[] = $route;
         }
         return $this->json(['contract_version' => PluginNextoolApiService::API_VERSION, 'routes' => $routes]);
      });
   }
}
