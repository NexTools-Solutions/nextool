<?php
/**
 * NexTool -- dispatcher de rotinas dos módulos (nextool-dev#281, S1 da auditoria das crons de 02/10).
 *
 * O GLPI executa no máximo `cron_limit` ações automáticas por minuto, core antes de plugin. Com cada módulo
 * registrando as próprias CronTasks frequentes, a fila satura e as de 1 min rodam a cada 3-4 min, quase
 * sempre sem trabalho. Aqui a base ocupa UMA vaga (`nextoolJobs`, a cada minuto) e reparte o tempo entre
 * as rotinas que os módulos declaram em `getScheduledJobs()`.
 *
 * Fica como CronTask própria o que precisa: envio com espaçamento deliberado entre mensagens
 * (`whatsappbot_queue_process`, anti-banimento) e tarefas diárias ou pesadas.
 *
 * Rodada (orçamento total BUDGET_SECONDS, cooperativo):
 *  - chave `jobs_dispatcher_enabled` (plugin:nextool, padrão 1) desligada: não roda nada. É interruptor de
 *    emergência, não fallback: as CronTasks que os módulos migraram não existem mais;
 *  - coleta os jobs dos módulos HABILITADOS; desliga (state=0) a CronTask que um job declara em `replaces`
 *    e que ainda exista (cliente que atualizou o módulo antes da base);
 *  - roda os vencidos, do mais atrasado ao menos, e quem estourou o orçamento na rodada anterior por último;
 *  - por job: `housekeeping` (retenção) SEMPRE, `run` só com `active()` verdadeiro; trava por job
 *    (a mesma do botão "Executar agora"); exceção isolada;
 *  - 5 falhas seguidas pausam o job por 2x o intervalo dele, dobrando a cada falha até 1 h; um sucesso
 *    tira a pausa.
 *    Estourar o tempo NÃO pausa: só registra e manda o job para o fim da próxima rodada.
 *
 * Processo que morre no meio (erro fatal, OOM, kill) deixa a CronTask em "em execução" para sempre: o
 * GLPI não destrava sozinho (incidente glpisync na JMBA, 47 dias parado). Por isso a rodada segura a
 * trava `roundLockName()` (o MariaDB a solta quando a conexão cai: é a prova de morte que o vigia,
 * `PluginNextoolJobWatchdog`, usa para destravar) e cada job grava `last_started` antes de rodar
 * (`last_started > last_run` com a trava do job livre = o job derrubou o processo; conta como falha
 * na rodada seguinte, então um job que mata o processo toda vez também acaba pausado).
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolJobDispatcher {

   public const TASK_NAME      = 'nextoolJobs';
   public const TABLE          = 'glpi_plugin_nextool_main_jobs';
   public const CONFIG_KEY     = 'jobs_dispatcher_enabled';
   public const BUDGET_SECONDS = 45;
   /** Margem: não começa job novo com menos que isso de orçamento. */
   public const START_MARGIN   = 2.0;
   /** Orçamento do "Executar agora" (fora da CronTask). */
   public const MANUAL_SECONDS = 30;
   public const MIN_EVERY      = 60;
   public const MAX_EVERY      = 3600;
   public const MAX_FAILS      = 5;
   public const MAX_PAUSE      = 3600;

   public static function getTypeName($nb = 0) {
      return __('Rotinas do NexTool', 'nextool');
   }

   public static function cronInfo($name) {
      if ($name === self::TASK_NAME) {
         return [
            'description' => __('Executa as rotinas frequentes dos módulos NexTool numa única ação automática', 'nextool'),
         ];
      }
      return [];
   }

   /**
    * CronTask `nextoolJobs` (MODE_EXTERNAL, a cada minuto).
    *
    * @return int 1 = algum job trabalhou; 0 = nada a fazer; -1 = algum job falhou e nenhum trabalhou.
    */
   public static function cronNextoolJobs(CronTask $task): int {
      require_once __DIR__ . '/jobcontext.class.php';
      if (!self::isEnabled()) {
         $task->log(__('Rotinas do NexTool desligadas (jobs_dispatcher_enabled = 0)', 'nextool'));
         return 0;
      }
      $trava = self::roundLockName();
      $status = self::tryLock($trava);
      if ($status === false) {
         $task->log(__('Outra rodada das rotinas ainda está em execução', 'nextool'));
         return 0;
      }
      // null = o banco não respondeu ao GET_LOCK: roda sem a trava (comportamento anterior), só o vigia
      // perde a prova de morte desta rodada.
      try {
         $now = time();
         self::reapCrashed($now, PluginNextoolJobContext::forTask($task, 0));
         return self::runRound(PluginNextoolJobContext::forTask($task, self::BUDGET_SECONDS), $now);
      } finally {
         if ($status === true) {
            self::unlock($trava);
         }
      }
   }

   /** Chave de emergência. Padrão ligado. */
   public static function isEnabled(): bool {
      if (!class_exists('Config')) {
         return true;
      }
      $cfg = Config::getConfigurationValues('plugin:nextool', [self::CONFIG_KEY]);
      return (string) ($cfg[self::CONFIG_KEY] ?? '1') !== '0';
   }

   /**
    * Uma rodada. Pública para o teste injetar o relógio (`$now`) e um contexto curto.
    *
    * @param array<int, array>|null $jobs jobs já normalizados (teste); null = coleta dos módulos
    */
   public static function runRound(PluginNextoolJobContext $ctx, int $now, ?array $jobs = null): int {
      if (!self::tableReady()) {
         $ctx->log('tabela ' . self::TABLE . ' ausente: rode a atualização do plugin');
         return 0;
      }
      $jobs = $jobs ?? self::collectJobs($ctx);
      if ($jobs === []) {
         return 0;
      }
      foreach ($jobs as $job) {
         self::disableReplaced($job, $ctx);
      }

      $state = self::loadState();
      $due = [];
      foreach ($jobs as $job) {
         $row = $state[self::stateKey($job)] ?? null;
         if (!self::isDue($job, $row, $now)) {
            continue;
         }
         $lastRun = ($row !== null && !empty($row['last_run'])) ? strtotime((string) $row['last_run']) : false;
         $due[] = [
            'job'     => $job,
            'overrun' => (int) ($row['last_overrun'] ?? 0),
            'atraso'  => $lastRun === false ? PHP_INT_MAX : $now - ($lastRun + (int) $job['every']),
         ];
      }
      // Quem estourou o orçamento vai por último; entre iguais, o mais atrasado primeiro.
      usort($due, static function (array $a, array $b): int {
         return [$a['overrun'], -$a['atraso']] <=> [$b['overrun'], -$b['atraso']];
      });

      $trabalhou = false;
      $falhou = false;
      foreach ($due as $i => $item) {
         if ($ctx->expired(self::START_MARGIN)) {
            $ctx->log(sprintf('orçamento esgotado; %d rotina(s) ficam para a próxima rodada', count($due) - $i));
            break;
         }
         $res = self::execute($item['job'], $ctx, $now, $state[self::stateKey($item['job'])] ?? null);
         if ($res['result'] === null) {
            continue; // outra execução segurava a trava
         }
         if ($res['result'] > 0) {
            $trabalhou = true;
         } elseif ($res['result'] < 0) {
            $falhou = true;
         }
      }

      if ($trabalhou) {
         return 1;
      }
      return $falhou ? -1 : 0;
   }

   /**
    * Jobs dos módulos habilitados, já validados. Módulo que lança exceção ou declara job inválido é
    * ignorado (e registrado), sem derrubar os outros.
    *
    * @return array<int, array{module_key:string, key:string, every:int, run:callable, active:?callable, housekeeping:?callable, replaces:?array}>
    */
   public static function collectJobs(?PluginNextoolJobContext $ctx = null): array {
      global $DB;
      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return [];
      }
      require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
      $manager = PluginNextoolModuleManager::getInstance();

      $jobs = [];
      foreach ($DB->request([
         'SELECT' => ['module_key'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
         'WHERE'  => ['is_enabled' => 1, 'is_installed' => 1],
         'ORDER'  => 'module_key',
      ]) as $row) {
         $moduleKey = (string) $row['module_key'];
         try {
            $module = $manager->getModule($moduleKey);
            if ($module === null || !method_exists($module, 'getScheduledJobs')) {
               continue;
            }
            $declarados = $module->getScheduledJobs();
         } catch (\Throwable $e) {
            self::warn($ctx, sprintf('%s: getScheduledJobs falhou: %s', $moduleKey, $e->getMessage()));
            continue;
         }
         if (!is_array($declarados)) {
            continue;
         }
         foreach ($declarados as $decl) {
            $job = self::normalize($moduleKey, $decl);
            if (is_string($job)) {
               self::warn($ctx, sprintf('%s: rotina ignorada (%s)', $moduleKey, $job));
               continue;
            }
            $jobs[] = $job;
         }
      }
      return $jobs;
   }

   /**
    * Valida e normaliza a declaração de um job. Devolve o motivo (string) quando inválida.
    *
    * @return array|string
    */
   public static function normalize(string $moduleKey, $decl) {
      if (!is_array($decl)) {
         return 'declaração não é array';
      }
      $key = (string) ($decl['key'] ?? '');
      if (!preg_match('/^[a-z0-9_]{1,64}$/', $key)) {
         return 'key inválida';
      }
      $every = (int) ($decl['every'] ?? 0);
      if ($every < self::MIN_EVERY || $every > self::MAX_EVERY) {
         return sprintf('%s: every fora de %d..%d', $key, self::MIN_EVERY, self::MAX_EVERY);
      }
      if (!isset($decl['run']) || !is_callable($decl['run'])) {
         return $key . ': run não é callable';
      }
      foreach (['active', 'housekeeping'] as $opcional) {
         if (isset($decl[$opcional]) && !is_callable($decl[$opcional])) {
            return sprintf('%s: %s não é callable', $key, $opcional);
         }
      }
      $replaces = null;
      if (isset($decl['replaces'])) {
         $r = $decl['replaces'];
         if (!is_array($r) || count($r) !== 2 || !is_string($r[0] ?? null) || !is_string($r[1] ?? null)) {
            return $key . ': replaces deve ser [itemtype, nome]';
         }
         // Um módulo só desliga CronTask da própria classe (PluginNextool<Modulo>...).
         if (stripos($r[0], 'PluginNextool' . ucfirst($moduleKey)) !== 0) {
            return $key . ': replaces aponta para CronTask de outro módulo';
         }
         $replaces = [$r[0], $r[1]];
      }
      return [
         'module_key'   => $moduleKey,
         'key'          => $key,
         'every'        => $every,
         'run'          => $decl['run'],
         'active'       => $decl['active'] ?? null,
         'housekeeping' => $decl['housekeeping'] ?? null,
         'replaces'     => $replaces,
      ];
   }

   /** Vencido e não pausado. */
   public static function isDue(array $job, ?array $row, int $now): bool {
      if ($row !== null && !empty($row['paused_until']) && strtotime((string) $row['paused_until']) > $now) {
         return false;
      }
      if ($row === null || empty($row['last_run'])) {
         return true;
      }
      return strtotime((string) $row['last_run']) + (int) $job['every'] <= $now;
   }

   /**
    * Executa um job sob a trava dele e grava o estado.
    *
    * @return array{result:?int, message:string, duration_ms:int}  result null = trava ocupada
    */
   private static function execute(array $job, PluginNextoolJobContext $ctx, int $now, ?array $row): array {
      $trava = self::lockName($job['module_key'], $job['key']);
      if (!self::lock($trava)) {
         return ['result' => null, 'message' => 'em execução por outro processo', 'duration_ms' => 0];
      }
      $jctx = $ctx->scoped($job['module_key'] . '/' . $job['key']);
      $row = self::markStarted($job, $row, $now);
      $inicio = microtime(true);
      $result = 0;
      $erro = '';
      $ativo = null;
      try {
         if ($job['housekeeping'] !== null) {
            ($job['housekeeping'])($jctx);
         }
         $ativo = $job['active'] === null ? true : (bool) ($job['active'])();
         if ($ativo) {
            $result = (int) ($job['run'])($jctx);
         }
      } catch (\Throwable $e) {
         $result = -1;
         $erro = get_class($e) . ': ' . $e->getMessage();
         $jctx->log('falhou: ' . $erro);
         if (class_exists('Toolbox')) {
            Toolbox::logInFile('plugin_nextool', sprintf("jobs: %s/%s falhou: %s\n", $job['module_key'], $job['key'], $erro));
         }
         // Painel de diagnóstico do módulo (module_error, motivo `rotina`); a rodada segue como antes.
         require_once __DIR__ . '/moduleerror.class.php';
         PluginNextoolModuleError::recordCaught($e, 'rotina', (string) $job['module_key']);
      } finally {
         self::unlock($trava);
      }
      $duracao = (int) round((microtime(true) - $inicio) * 1000);
      $overrun = $ctx->timeLeft() < 0 ? 1 : 0;
      if ($overrun) {
         $jctx->log(sprintf('passou do orçamento da rodada (%d ms); vai para o fim da próxima', $duracao));
      }
      $mensagem = $erro !== '' ? $erro : $jctx->lastMessage();
      if ($ativo === false && $erro === '' && $mensagem === '') {
         $mensagem = __('Funcionalidade desligada: só a limpeza rodou', 'nextool');
      }
      self::saveResult($job, $row, $now, $result, $duracao, $overrun, $mensagem);

      return ['result' => $result, 'message' => $mensagem, 'duration_ms' => $duracao];
   }

   private static function saveResult(array $job, ?array $row, int $now, int $result, int $duracao, int $overrun, string $mensagem): void {
      global $DB;
      [$fails, $pausa] = self::failState((int) ($row['fails'] ?? 0), $result, (int) $job['every'], $now);
      $dados = [
         'last_run'         => date('Y-m-d H:i:s', $now),
         'last_result'      => $result,
         'last_duration_ms' => $duracao,
         'last_overrun'     => $overrun,
         'last_message'     => mb_substr($mensagem, 0, 255),
         'fails'            => $fails,
         'paused_until'     => $pausa,
         'date_mod'         => date('Y-m-d H:i:s'),
      ];
      $chave = ['module_key' => $job['module_key'], 'job_key' => $job['key']];
      // `last_message` é texto livre (mensagem de exceção): no GLPI 10 o banco não escapa valores e um
      // apóstrofo quebrava o UPDATE, a rotina não registrava a falha e rodava de novo a cada minuto.
      require_once NEXTOOL_PHP_DIR . '/inc/dbcompat.class.php';
      if ($row === null || empty($row['id'])) {
         $DB->insert(self::TABLE, PluginNextoolDbCompat::row($chave + $dados));
      } else {
         $DB->update(self::TABLE, PluginNextoolDbCompat::row($dados), ['id' => (int) $row['id']]);
      }
   }

   /**
    * Falhas seguidas e pausa depois de um resultado. 5 falhas pausam por 2x o intervalo do job, dobrando
    * a cada falha seguinte, até MAX_PAUSE; resultado >= 0 zera.
    *
    * @return array{0:int, 1:?string} [falhas, pausado até (Y-m-d H:i:s) ou null]
    */
   public static function failState(int $fails, int $result, int $every, int $now): array {
      if ($result >= 0) {
         return [0, null];
      }
      $fails++;
      $pausa = null;
      if ($fails >= self::MAX_FAILS) {
         $segundos = (int) min(self::MAX_PAUSE, $every * (2 ** min(10, $fails - self::MAX_FAILS + 1)));
         $pausa = date('Y-m-d H:i:s', $now + $segundos);
      }
      return [$fails, $pausa];
   }

   /**
    * Grava `last_started` antes do run (mesmo relógio do `last_run`: só um job que não terminou fica com
    * `last_started > last_run`). Devolve a linha com o id, para o saveResult atualizar em vez de inserir.
    */
   private static function markStarted(array $job, ?array $row, int $now): ?array {
      global $DB;
      if (!self::hasStartedColumn()) {
         return $row;
      }
      $quando = date('Y-m-d H:i:s', $now);
      try {
         if ($row === null || empty($row['id'])) {
            $DB->insert(self::TABLE, [
               'module_key'   => $job['module_key'],
               'job_key'      => $job['key'],
               'last_started' => $quando,
               'date_mod'     => date('Y-m-d H:i:s'),
            ]);
            $novo = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['module_key' => $job['module_key'], 'job_key' => $job['key']], 'LIMIT' => 1])->current();
            return $novo ?: $row;
         }
         $DB->update(self::TABLE, ['last_started' => $quando], ['id' => (int) $row['id']]);
         $row['last_started'] = $quando;
      } catch (\Throwable $e) {
         // sem a marca, o job roda igual; só a atribuição de queda fica cega
      }
      return $row;
   }

   /** Coluna `last_started` (base com o vigia). Cliente no meio do update ainda não a tem. */
   private static function hasStartedColumn(): bool {
      static $tem = null;
      if ($tem === null) {
         global $DB;
         $tem = isset($DB) && $DB->tableExists(self::TABLE) && $DB->fieldExists(self::TABLE, 'last_started', false);
      }
      return $tem;
   }

   /**
    * Jobs que começaram e não terminaram (o processo morreu dentro deles), com a trava do job livre (não é
    * um "Executar agora" em andamento).
    *
    * @return array<int, array> linhas da tabela
    */
   public static function getCrashedRows(): array {
      global $DB;
      if (!self::hasStartedColumn()) {
         return [];
      }
      $out = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['NOT' => ['last_started' => null]]]) as $row) {
         $inicio = strtotime((string) $row['last_started']);
         $fim = empty($row['last_run']) ? false : strtotime((string) $row['last_run']);
         if ($inicio === false || ($fim !== false && $inicio <= $fim)) {
            continue;
         }
         if (self::isLockFree(self::lockName((string) $row['module_key'], (string) $row['job_key'])) !== true) {
            continue;
         }
         $out[] = $row;
      }
      return $out;
   }

   /**
    * Registra como falha os jobs que derrubaram o processo na rodada anterior. Roda no começo da rodada,
    * já com a trava da rodada: um fatal (que o try/catch não pega) passa a contar e a pausar como exceção.
    *
    * @return string[] "modulo/job" registrados
    */
   public static function reapCrashed(int $now, ?PluginNextoolJobContext $ctx = null): array {
      global $DB;
      $linhas = self::getCrashedRows();
      if ($linhas === []) {
         return [];
      }
      $every = [];
      try {
         foreach (self::collectJobs() as $job) {
            $every[self::stateKey($job)] = (int) $job['every'];
         }
      } catch (\Throwable $e) {
         // sem o intervalo declarado, usa o mínimo
      }
      $mensagem = __('O processo terminou durante esta rotina, sem concluir (erro fatal ou processo encerrado)', 'nextool');
      $feitos = [];
      foreach ($linhas as $row) {
         $chave = $row['module_key'] . '/' . $row['job_key'];
         [$fails, $pausa] = self::failState((int) $row['fails'], -1, $every[$chave] ?? self::MIN_EVERY, $now);
         $DB->update(self::TABLE, [
            'last_run'     => date('Y-m-d H:i:s', $now),
            'last_result'  => -1,
            'last_message' => mb_substr($mensagem, 0, 255),
            'fails'        => $fails,
            'paused_until' => $pausa,
            'date_mod'     => date('Y-m-d H:i:s'),
         ], ['id' => (int) $row['id']]);
         $feitos[] = $chave;
         self::warn($ctx, sprintf('%s: %s (falhas seguidas: %d)', $chave, $mensagem, $fails));
      }
      return $feitos;
   }

   /** Trava da rodada inteira: segurada pela CronTask enquanto roda; livre com o processo morto. */
   public static function roundLockName(): string {
      global $DB;
      return 'nxjobs_round_' . substr(md5((string) ($DB->dbdefault ?? '')), 0, 24);
   }

   /**
    * Desliga (state=0) a CronTask que o job substitui, se ela ainda existir ligada. Cobre o cliente que
    * atualizou o módulo numa base sem o dispatcher e depois atualizou a base: sem isto, o trabalho rodaria
    * duas vezes. Idempotente e barato (uma consulta por job com `replaces`).
    */
   private static function disableReplaced(array $job, PluginNextoolJobContext $ctx): void {
      global $DB;
      if ($job['replaces'] === null) {
         return;
      }
      [$itemtype, $nome] = $job['replaces'];
      foreach ($DB->request([
         'SELECT' => ['id', 'state'],
         'FROM'   => 'glpi_crontasks',
         'WHERE'  => ['itemtype' => $itemtype, 'name' => $nome],
      ]) as $cron) {
         if ((int) $cron['state'] !== CronTask::STATE_DISABLE) {
            $DB->update('glpi_crontasks', ['state' => CronTask::STATE_DISABLE], ['id' => (int) $cron['id']]);
            $ctx->log(sprintf('ação automática %s/%s desligada: substituída pela rotina %s/%s', $itemtype, $nome, $job['module_key'], $job['key']));
         }
      }
   }

   /**
    * "Executar agora" da tela: roda o job fora da CronTask, com orçamento próprio e a mesma trava.
    *
    * @return array{ok:bool, result:?int, message:string}
    */
   public static function runNow(string $moduleKey, string $jobKey): array {
      require_once __DIR__ . '/jobcontext.class.php';
      if (!self::tableReady()) {
         return ['ok' => false, 'result' => null, 'message' => __('Tabela de rotinas ausente: atualize o plugin', 'nextool')];
      }
      foreach (self::collectJobs() as $job) {
         if ($job['module_key'] === $moduleKey && $job['key'] === $jobKey) {
            $state = self::loadState();
            $res = self::execute($job, PluginNextoolJobContext::forTask(null, self::MANUAL_SECONDS), time(), $state[self::stateKey($job)] ?? null);
            if ($res['result'] === null) {
               return ['ok' => false, 'result' => null, 'message' => __('A rotina já está em execução', 'nextool')];
            }
            return ['ok' => $res['result'] >= 0, 'result' => $res['result'], 'message' => $res['message']];
         }
      }
      return ['ok' => false, 'result' => null, 'message' => __('Rotina não encontrada ou módulo desativado', 'nextool')];
   }

   /** "Retomar": zera as falhas e a pausa. */
   public static function resume(string $moduleKey, string $jobKey): bool {
      global $DB;
      if (!self::tableReady()) {
         return false;
      }
      return (bool) $DB->update(self::TABLE, ['fails' => 0, 'paused_until' => null, 'date_mod' => date('Y-m-d H:i:s')], [
         'module_key' => $moduleKey,
         'job_key'    => $jobKey,
      ]);
   }

   /**
    * Linhas para a tela: jobs declarados pelos módulos habilitados, com o estado gravado.
    *
    * @return array<int, array{module_key:string, key:string, every:int, state:?array}>
    */
   public static function getStatusRows(): array {
      if (!self::tableReady()) {
         return [];
      }
      $state = self::loadState();
      $linhas = [];
      foreach (self::collectJobs() as $job) {
         $linhas[] = [
            'module_key' => $job['module_key'],
            'key'        => $job['key'],
            'every'      => $job['every'],
            'state'      => $state[self::stateKey($job)] ?? null,
         ];
      }
      return $linhas;
   }

   /**
    * Linha de estado sem dono: módulo desativado ou desinstalado, ou rotina que o módulo não declara mais.
    * Módulo ativo que não carrega ou cujo getScheduledJobs() lança NÃO conta como sem dono: a rotina dele
    * existe e está parada.
    */
   public static function isOrphan(string $moduleKey, string $jobKey): bool {
      global $DB;
      $ativo = $DB->request([
         'SELECT' => ['module_key'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
         'WHERE'  => ['module_key' => $moduleKey, 'is_enabled' => 1, 'is_installed' => 1],
         'LIMIT'  => 1,
      ]);
      if (count($ativo) === 0) {
         return true;
      }
      try {
         require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
         $module = PluginNextoolModuleManager::getInstance()->getModule($moduleKey);
         if ($module === null) {
            return false;
         }
         $declarados = method_exists($module, 'getScheduledJobs') ? $module->getScheduledJobs() : [];
      } catch (\Throwable $e) {
         return false;
      }
      if (!is_array($declarados)) {
         return false;
      }
      foreach ($declarados as $decl) {
         if (is_array($decl) && (string) ($decl['key'] ?? '') === $jobKey) {
            return false;
         }
      }
      return true;
   }

   /** Módulo desativado: as falhas e a pausa não valem mais. Desinstalado ($delete): apaga o estado das rotinas. */
   public static function forgetModule(string $moduleKey, bool $delete = false): void {
      global $DB;
      if (!self::tableReady()) {
         return;
      }
      try {
         if ($delete) {
            $DB->delete(self::TABLE, ['module_key' => $moduleKey]);
         } else {
            $DB->update(self::TABLE, ['fails' => 0, 'paused_until' => null], ['module_key' => $moduleKey]);
         }
      } catch (\Throwable $e) {
         self::warn(null, sprintf('%s: estado das rotinas não foi limpo: %s', $moduleKey, $e->getMessage()));
      }
   }

   public static function tableReady(): bool {
      global $DB;
      return isset($DB) && $DB->tableExists(self::TABLE);
   }

   /** @return array<string, array> estado por "modulo/job" */
   private static function loadState(): array {
      global $DB;
      $out = [];
      foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
         $out[$row['module_key'] . '/' . $row['job_key']] = $row;
      }
      return $out;
   }

   private static function stateKey(array $job): string {
      return $job['module_key'] . '/' . $job['key'];
   }

   private static function warn(?PluginNextoolJobContext $ctx, string $msg): void {
      if ($ctx !== null) {
         $ctx->log($msg);
      } elseif (class_exists('Toolbox')) {
         Toolbox::logInFile('plugin_nextool', 'jobs: ' . $msg . "\n");
      }
   }

   /** Nome da trava: por banco (dois GLPIs no mesmo MariaDB não disputam) e por job; até 64 caracteres. */
   private static function lockName(string $moduleKey, string $jobKey): string {
      global $DB;
      return 'nxjob_' . substr(md5((string) ($DB->dbdefault ?? '') . '|' . $moduleKey . '|' . $jobKey), 0, 24);
   }

   private static function lock(string $trava): bool {
      return self::tryLock($trava) === true;
   }

   /** GET_LOCK, por padrão sem espera: true = pegou, false = outra conexão segura, null = o banco não respondeu. */
   public static function tryLock(string $trava, int $espera = 0): ?bool {
      $l = self::lockQuery(sprintf("SELECT GET_LOCK('%s', %d) AS l", $trava, $espera));
      return $l === null ? null : $l === 1;
   }

   /** IS_FREE_LOCK: true = ninguém segura (processo dono morreu ou terminou), false = segurada, null = erro. */
   public static function isLockFree(string $trava): ?bool {
      $l = self::lockQuery(sprintf("SELECT IS_FREE_LOCK('%s') AS l", $trava));
      return $l === null ? null : $l === 1;
   }

   private static function lockQuery(string $sql): ?int {
      global $DB;
      $metodo = method_exists($DB, 'doQuery') ? 'doQuery' : 'query'; // doQuery só a partir do GLPI 10.0.7
      try {
         $res = $DB->$metodo($sql);
      } catch (\Throwable $e) {
         return null;
      }
      if (!$res instanceof \mysqli_result) {
         return null;
      }
      $row = $res->fetch_assoc();
      return isset($row['l']) ? (int) $row['l'] : null;
   }

   public static function unlock(string $trava): void {
      global $DB;
      $metodo = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';
      try {
         $DB->$metodo(sprintf("SELECT RELEASE_LOCK('%s')", $trava));
      } catch (\Throwable $e) {
         // a trava cai sozinha quando a conexão fecha
      }
   }
}
