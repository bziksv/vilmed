<?php

namespace Titlo\Relevance;

class BatchQueue
{
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';
	public const STATUS_SKIPPED = 'skipped';
	public const STATUS_CANCELLED = 'cancelled';

	/** Дата/время для очереди — всегда Europe/Moscow (не UTC php.ini). */
	public static function now(): string
	{
		try {
			return (new \DateTime('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
		} catch (\Throwable $e) {
			return date('Y-m-d H:i:s');
		}
	}

	/**
	 * Возраст UPDATED_AT/CREATED_AT в секундах (парсинг как Europe/Moscow).
	 */
	public static function ageSeconds(?string $datetime): int
	{
		$datetime = trim((string) $datetime);
		if ($datetime === '') {
			return 0;
		}
		try {
			$tz = new \DateTimeZone('Europe/Moscow');
			$then = new \DateTime($datetime, $tz);
			$now = new \DateTime('now', $tz);
			return max(0, $now->getTimestamp() - $then->getTimestamp());
		} catch (\Throwable $e) {
			$ts = strtotime($datetime);
			return $ts ? max(0, time() - $ts) : 0;
		}
	}

	/**
	 * Атомарный claim queued → running с lease. false = уже забрал другой воркер.
	 */
	public static function claim(int $id): bool
	{
		self::ensureSchema();
		$id = (int) $id;
		if ($id <= 0) {
			return false;
		}
		global $DB;
		$now = self::now();
		$token = self::newWorkerToken();
		$lease = self::leaseUntilTs();
		// STEP не трогаем: у refine уже generate + HISTORY_ID
		$DB->Query("
			UPDATE titlo_relevance_queue SET
				STATUS = '" . self::STATUS_RUNNING . "',
				ERROR = NULL,
				WORKER_TOKEN = '" . $DB->ForSql($token) . "',
				LEASE_UNTIL = '" . $DB->ForSql($lease) . "',
				UPDATED_AT = '" . $DB->ForSql($now) . "'
			WHERE ID = " . $id . "
			  AND STATUS = '" . self::STATUS_QUEUED . "'
		");

		return self::affectedRows() > 0;
	}

	/**
	 * Эксклюзивный лок строки на время одного тика (agent ↔ UI poll).
	 * MySQL GET_LOCK — per-connection, снимается в finally / при обрыве.
	 */
	public static function tryWorkerLock(int $id): bool
	{
		$id = (int) $id;
		if ($id <= 0) {
			return false;
		}
		global $DB;
		$name = 'titlo_rel_q_' . $id;
		$row = $DB->Query("SELECT GET_LOCK('" . $DB->ForSql($name) . "', 0) AS L")->Fetch();

		return (int) ($row['L'] ?? 0) === 1;
	}

	public static function releaseWorkerLock(int $id): void
	{
		$id = (int) $id;
		if ($id <= 0) {
			return;
		}
		global $DB;
		$name = 'titlo_rel_q_' . $id;
		$DB->Query("SELECT RELEASE_LOCK('" . $DB->ForSql($name) . "')");
	}

	/**
	 * @deprecated use tryWorkerLock — оставлен для совместимости вызовов
	 */
	public static function acquireRunningLease(int $id): bool
	{
		return self::tryWorkerLock($id);
	}

	protected static function newWorkerToken(): string
	{
		try {
			return bin2hex(random_bytes(8));
		} catch (\Throwable $e) {
			return substr(md5(uniqid((string) mt_rand(), true)), 0, 16);
		}
	}

	protected static function leaseUntilTs(): string
	{
		$base = strtotime(self::now());
		if ($base === false) {
			$base = time();
		}

		return date('Y-m-d H:i:s', $base + self::LEASE_SECONDS);
	}

	protected static function affectedRows(): int
	{
		global $DB;
		if (method_exists($DB, 'AffectedRowsCount')) {
			return (int) $DB->AffectedRowsCount();
		}
		if (isset($DB->db_Conn) && is_object($DB->db_Conn) && property_exists($DB->db_Conn, 'affected_rows')) {
			return (int) $DB->db_Conn->affected_rows;
		}

		return 0;
	}

	public const STEP_ANALYZE = 'analyze';
	public const STEP_WAIT_ANALYSIS = 'wait_analysis';
	public const STEP_GENERATE = 'generate';
	public const STEP_WAIT_GENERATE = 'wait_generate';
	public const STEP_GENERATE_PREVIEW = 'generate_preview';
	public const STEP_WAIT_GENERATE_PREVIEW = 'wait_generate_preview';
	public const STEP_SAVE = 'save';
	public const STEP_RECHECK = 'recheck';
	public const STEP_WAIT_RECHECK = 'wait_recheck';
	public const STEP_DONE = 'done';

	public const POLICY_OVERWRITE = 'overwrite';
	public const POLICY_SKIP = 'skip';

	public const MODE_FULL = 'full';
	public const MODE_ANALYZE_ONLY = 'analyze_only';
	public const MODE_REFINE = 'refine';

	public const SCHEMA_VER = '1.4.0';
	public const LEASE_SECONDS = 120;

	public static function normalizeRunMode(string $runMode): string
	{
		$runMode = strtolower(trim($runMode));
		if ($runMode === self::MODE_ANALYZE_ONLY) {
			return self::MODE_ANALYZE_ONLY;
		}
		if ($runMode === self::MODE_REFINE) {
			return self::MODE_REFINE;
		}

		return self::MODE_FULL;
	}

	public static function runModeLabel(string $runMode): string
	{
		$runMode = self::normalizeRunMode($runMode);
		if ($runMode === self::MODE_ANALYZE_ONLY) {
			return 'только анализ';
		}
		if ($runMode === self::MODE_REFINE) {
			return 'повторная доработка';
		}

		return 'полная';
	}

	/** @var bool */
	protected static $schemaReady = false;

	public static function ensureSchema(): void
	{
		if (self::$schemaReady) {
			return;
		}
		global $DB;
		$DB->Query("
			CREATE TABLE IF NOT EXISTS titlo_relevance_queue (
				ID int(11) NOT NULL AUTO_INCREMENT,
				ENTITY_TYPE char(1) NOT NULL DEFAULT 'E',
				ENTITY_ID int(11) NOT NULL DEFAULT 0,
				URL varchar(2048) NOT NULL DEFAULT '',
				PHRASE varchar(255) NOT NULL DEFAULT '',
				STATUS varchar(32) NOT NULL DEFAULT 'queued',
				STEP varchar(32) NOT NULL DEFAULT 'analyze',
				HISTORY_ID int(11) DEFAULT NULL,
				ANALYSIS_ID varchar(64) DEFAULT NULL,
				GEN_RECORD_ID int(11) DEFAULT NULL,
				GEN_PREVIEW_RECORD_ID int(11) DEFAULT NULL,
				DETAIL_TEXT mediumtext,
				PREVIEW_TEXT mediumtext,
				PROMPT_DETAIL_ID int(11) NOT NULL DEFAULT 0,
				PROMPT_PREVIEW_ID int(11) NOT NULL DEFAULT 0,
				GEN_PREVIEW char(1) NOT NULL DEFAULT 'N',
				EXISTING_POLICY varchar(16) NOT NULL DEFAULT 'overwrite',
				TLP_MISSING_LIMIT int(11) NOT NULL DEFAULT 300,
				TLP_DIFF_LIMIT int(11) NOT NULL DEFAULT 5,
				WORK_HISTORY_ID int(11) DEFAULT NULL,
				RUN_MODE varchar(16) NOT NULL DEFAULT 'full',
				BATCH_KEY varchar(64) NOT NULL DEFAULT '',
				WORKER_TOKEN varchar(32) NOT NULL DEFAULT '',
				LEASE_UNTIL datetime DEFAULT NULL,
				ERROR text,
				CREATED_AT datetime DEFAULT NULL,
				UPDATED_AT datetime DEFAULT NULL,
				PRIMARY KEY (ID),
				KEY ix_status (STATUS),
				KEY ix_entity (ENTITY_TYPE, ENTITY_ID),
				KEY ix_batch (BATCH_KEY),
				KEY ix_step (STATUS, STEP, ID),
				KEY ix_lease (STATUS, LEASE_UNTIL)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8
		");

		$cols = self::existingColumns();
		$alters = [
			'STEP' => "ALTER TABLE titlo_relevance_queue ADD COLUMN STEP varchar(32) NOT NULL DEFAULT 'analyze' AFTER STATUS",
			'GEN_RECORD_ID' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN GEN_RECORD_ID int(11) DEFAULT NULL AFTER ANALYSIS_ID',
			'GEN_PREVIEW_RECORD_ID' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN GEN_PREVIEW_RECORD_ID int(11) DEFAULT NULL AFTER GEN_RECORD_ID',
			'GEN_ATTEMPTS' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN GEN_ATTEMPTS int(11) NOT NULL DEFAULT 0 AFTER GEN_PREVIEW_RECORD_ID',
			'DETAIL_TEXT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN DETAIL_TEXT mediumtext AFTER GEN_PREVIEW_RECORD_ID',
			'PREVIEW_TEXT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN PREVIEW_TEXT mediumtext AFTER DETAIL_TEXT',
			'PROMPT_DETAIL_ID' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN PROMPT_DETAIL_ID int(11) NOT NULL DEFAULT 0 AFTER PREVIEW_TEXT',
			'PROMPT_PREVIEW_ID' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN PROMPT_PREVIEW_ID int(11) NOT NULL DEFAULT 0 AFTER PROMPT_DETAIL_ID',
			'GEN_PREVIEW' => "ALTER TABLE titlo_relevance_queue ADD COLUMN GEN_PREVIEW char(1) NOT NULL DEFAULT 'N' AFTER PROMPT_PREVIEW_ID",
			'EXISTING_POLICY' => "ALTER TABLE titlo_relevance_queue ADD COLUMN EXISTING_POLICY varchar(16) NOT NULL DEFAULT 'overwrite' AFTER GEN_PREVIEW",
			'TLP_MISSING_LIMIT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN TLP_MISSING_LIMIT int(11) NOT NULL DEFAULT 300 AFTER EXISTING_POLICY',
			'TLP_DIFF_LIMIT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN TLP_DIFF_LIMIT int(11) NOT NULL DEFAULT 5 AFTER TLP_MISSING_LIMIT',
			'WORK_HISTORY_ID' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN WORK_HISTORY_ID int(11) DEFAULT NULL AFTER TLP_DIFF_LIMIT',
			'RUN_MODE' => "ALTER TABLE titlo_relevance_queue ADD COLUMN RUN_MODE varchar(16) NOT NULL DEFAULT 'full' AFTER WORK_HISTORY_ID",
			'BATCH_KEY' => "ALTER TABLE titlo_relevance_queue ADD COLUMN BATCH_KEY varchar(64) NOT NULL DEFAULT '' AFTER RUN_MODE",
			'WORKER_TOKEN' => "ALTER TABLE titlo_relevance_queue ADD COLUMN WORKER_TOKEN varchar(32) NOT NULL DEFAULT '' AFTER BATCH_KEY",
			'LEASE_UNTIL' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN LEASE_UNTIL datetime DEFAULT NULL AFTER WORKER_TOKEN',
			'ANALYSIS_ENGINE' => "ALTER TABLE titlo_relevance_queue ADD COLUMN ANALYSIS_ENGINE varchar(16) NOT NULL DEFAULT '' AFTER RUN_MODE",
			'ANALYSIS_REGION' => "ALTER TABLE titlo_relevance_queue ADD COLUMN ANALYSIS_REGION varchar(32) NOT NULL DEFAULT '' AFTER ANALYSIS_ENGINE",
			'ANALYSIS_TOP' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN ANALYSIS_TOP int(11) NOT NULL DEFAULT 0 AFTER ANALYSIS_REGION',
			'POLLED_AT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN POLLED_AT datetime DEFAULT NULL AFTER LEASE_UNTIL',
			'GEN_STARTED_AT' => 'ALTER TABLE titlo_relevance_queue ADD COLUMN GEN_STARTED_AT datetime DEFAULT NULL AFTER GEN_ATTEMPTS',
		];
		foreach ($alters as $col => $sql) {
			if (!isset($cols[$col])) {
				$DB->Query($sql);
			}
		}

		// Старые CREATED_AT/UPDATED_AT писались в UTC (php default) — один раз сдвигаем в МСК.
		$tzVer = 'msk_1';
		if (\Bitrix\Main\Config\Option::get(Config::MODULE_ID, 'queue_datetime_tz', '') !== $tzVer) {
			$DB->Query('
				UPDATE titlo_relevance_queue SET
					CREATED_AT = IF(CREATED_AT IS NULL, NULL, DATE_ADD(CREATED_AT, INTERVAL 3 HOUR)),
					UPDATED_AT = IF(UPDATED_AT IS NULL, NULL, DATE_ADD(UPDATED_AT, INTERVAL 3 HOUR))
			');
			\Bitrix\Main\Config\Option::set(Config::MODULE_ID, 'queue_datetime_tz', $tzVer);
		}

		self::$schemaReady = true;
	}

	/**
	 * @return array<string, true>
	 */
	protected static function existingColumns(): array
	{
		global $DB;
		$out = [];
		$res = $DB->Query('SHOW COLUMNS FROM titlo_relevance_queue');
		while ($row = $res->Fetch()) {
			$field = (string) ($row['Field'] ?? $row['FIELD'] ?? '');
			if ($field !== '') {
				$out[$field] = true;
			}
		}
		return $out;
	}

	/**
	 * @param array{
	 *   prompt_detail_id?:int,prompt_preview_id?:int,gen_preview?:bool,
	 *   existing_policy?:string,tlp_missing_limit?:int,tlp_diff_limit?:int,
	 *   run_mode?:string,batch_key?:string
	 * } $opts
	 */
	public static function enqueue(string $entityType, int $entityId, string $url, string $phrase, array $opts = []): int
	{
		self::ensureSchema();
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$entityId = (int) $entityId;
		$url = trim($url);
		if ($entityId <= 0) {
			throw new \InvalidArgumentException('entity_id required');
		}
		$belongs = $entityType === 'S'
			? Config::sectionBelongsToCatalog($entityId)
			: Config::elementBelongsToCatalog($entityId);
		if (!$belongs) {
			throw new \InvalidArgumentException('entity not in catalog iblock');
		}
		if ($url === '' || !Config::isAllowedAnalysisUrl($url)) {
			throw new \InvalidArgumentException('url must belong to configured site host');
		}
		$phrase = trim($phrase);
		if ($phrase === '') {
			throw new \InvalidArgumentException('phrase required');
		}
		if (mb_strlen($phrase) > self::ANALYSIS_PHRASE_MAX) {
			throw new \InvalidArgumentException(
				'фраза ' . mb_strlen($phrase) . ' зн. — анализатор принимает до ' . self::ANALYSIS_PHRASE_MAX . ', сократите её в «Названиях»'
			);
		}
		if ($entityType === 'S' && self::excludedSectionIds([$entityId]) !== []) {
			throw new \InvalidArgumentException(self::ERROR_SECTION_EXCLUDED);
		}
		if ($entityType === 'E' && UserFields::isElementAutoSkipped($entityId)) {
			throw new \InvalidArgumentException(self::ERROR_ELEMENT_EXCLUDED);
		}

		$active = self::activeByEntityIds([$entityId], $entityType);
		if (isset($active[$entityId])) {
			throw new \InvalidArgumentException('already queued or running');
		}

		$policy = strtolower((string) ($opts['existing_policy'] ?? self::POLICY_OVERWRITE));
		if ($policy !== self::POLICY_SKIP) {
			$policy = self::POLICY_OVERWRITE;
		}
		$runMode = self::normalizeRunMode((string) ($opts['run_mode'] ?? self::MODE_FULL));
		$historyId = 0;
		$workHistoryId = 0;
		$step = self::STEP_ANALYZE;
		if ($runMode === self::MODE_REFINE) {
			$policy = self::POLICY_OVERWRITE;
			$scores = WorkHistory::mapLatestScores([$entityId], $entityType);
			$score = $scores[$entityId] ?? null;
			$historyId = (int) ($score['history_id'] ?? 0);
			$workHistoryId = (int) ($score['work_id'] ?? 0);
			if ($historyId <= 0) {
				throw new \InvalidArgumentException('нет прошлого анализа (history_id) — сначала полный проход или только анализ');
			}
			$step = self::STEP_GENERATE;
		}
		$missLim = (int) ($opts['tlp_missing_limit'] ?? 300);
		$diffLim = (int) ($opts['tlp_diff_limit'] ?? 5);
		if ($missLim < 0) {
			$missLim = 0;
		}
		if ($missLim > 500) {
			$missLim = 500;
		}
		if ($diffLim < 0) {
			$diffLim = 0;
		}
		if ($diffLim > 200) {
			$diffLim = 200;
		}

		global $DB;
		$now = self::now();
		$batchKey = trim((string) ($opts['batch_key'] ?? ''));
		if ($batchKey === '') {
			$batchKey = date('YmdHis') . '_' . substr(md5(uniqid('', true)), 0, 8);
		}
		$genPreview = !empty($opts['gen_preview']) ? 'Y' : 'N';
		$promptTypeDetail = $entityType === 'S' ? Prompts::TYPE_CATEGORY : Prompts::TYPE_DETAIL;
		$promptDetailId = Prompts::resolveEnqueuePromptId(
			$promptTypeDetail,
			(int) ($opts['prompt_detail_id'] ?? 0),
			$runMode
		);
		$promptPreviewId = 0;
		if ($genPreview === 'Y' && $entityType === 'E') {
			$promptPreviewId = Prompts::resolveEnqueuePromptId(
				Prompts::TYPE_PREVIEW,
				(int) ($opts['prompt_preview_id'] ?? 0),
				$runMode
			);
		}
		$histSql = $historyId > 0 ? (string) (int) $historyId : 'NULL';
		$workSql = $workHistoryId > 0 ? (string) (int) $workHistoryId : 'NULL';
		$analysis = Config::analysisParamsFromOpts($opts);

		$connection = \Bitrix\Main\Application::getConnection();
		$connection->startTransaction();
		try {
			$lock = $DB->Query("
				SELECT ID FROM titlo_relevance_queue
				WHERE ENTITY_TYPE = '" . $DB->ForSql($entityType) . "'
				  AND ENTITY_ID = " . (int) $entityId . "
				  AND STATUS IN ('" . self::STATUS_QUEUED . "','" . self::STATUS_RUNNING . "')
				LIMIT 1
				FOR UPDATE
			");
			if ($lock && $lock->Fetch()) {
				throw new \InvalidArgumentException('already queued or running');
			}
			$DB->Query("
				INSERT INTO titlo_relevance_queue
				(ENTITY_TYPE, ENTITY_ID, URL, PHRASE, STATUS, STEP, HISTORY_ID, WORK_HISTORY_ID,
				 PROMPT_DETAIL_ID, PROMPT_PREVIEW_ID, GEN_PREVIEW, EXISTING_POLICY,
				 TLP_MISSING_LIMIT, TLP_DIFF_LIMIT, RUN_MODE,
				 ANALYSIS_ENGINE, ANALYSIS_REGION, ANALYSIS_TOP,
				 BATCH_KEY, CREATED_AT, UPDATED_AT)
				VALUES (
					'" . $DB->ForSql($entityType) . "',
					" . (int) $entityId . ",
					'" . $DB->ForSql($url) . "',
					'" . $DB->ForSql($phrase) . "',
					'" . self::STATUS_QUEUED . "',
					'" . $DB->ForSql($step) . "',
					" . $histSql . ",
					" . $workSql . ",
					" . (int) $promptDetailId . ",
					" . (int) $promptPreviewId . ",
					'" . $genPreview . "',
					'" . $DB->ForSql($policy) . "',
					" . (int) $missLim . ",
					" . (int) $diffLim . ",
					'" . $DB->ForSql($runMode) . "',
					'" . $DB->ForSql($analysis['engine']) . "',
					'" . $DB->ForSql($analysis['region']) . "',
					" . (int) $analysis['top'] . ",
					'" . $DB->ForSql($batchKey) . "',
					'" . $DB->ForSql($now) . "',
					'" . $DB->ForSql($now) . "'
				)
			");
			$newId = (int) $DB->LastID();
			$connection->commitTransaction();
			self::supersedeFailed($entityType, [$entityId]);

			return $newId;
		} catch (\Throwable $e) {
			try {
				$connection->rollbackTransaction();
			} catch (\Throwable $ignore) {
			}
			throw $e;
		}
	}

	/**
	 * @param array<int, array{entity_id:int,url?:string,phrase?:string}> $items
	 * @param array{
	 *   entity_type?:string,prompt_detail_id?:int,prompt_preview_id?:int,gen_preview?:bool,
	 *   existing_policy?:string,tlp_missing_limit?:int,tlp_diff_limit?:int,
	 *   run_mode?:string,batch_key?:string
	 * } $opts
	 * @return array{ok:bool,batch_key:string,queued:int,errors:array<int,string>}
	 */
	public static function enqueueBatch(array $items, array $opts = []): array
	{
		self::ensureSchema();
		$entityType = strtoupper((string) ($opts['entity_type'] ?? 'E')) === 'S' ? 'S' : 'E';
		$batchKey = trim((string) ($opts['batch_key'] ?? ''));
		if ($batchKey === '') {
			$batchKey = date('YmdHis') . '_' . substr(md5(uniqid('', true)), 0, 8);
		}
		$opts['batch_key'] = $batchKey;
		if ($entityType === 'S') {
			// у категорий нет анонса
			$opts['gen_preview'] = false;
		}
		$queued = 0;
		$errors = [];
		foreach ($items as $item) {
			$id = (int) ($item['entity_id'] ?? 0);
			try {
				$entity = $entityType === 'S'
					? CatalogRepository::findSection($id)
					: CatalogRepository::findElement($id);
				if (!$entity) {
					throw new \InvalidArgumentException('not found');
				}
				$url = trim((string) ($item['url'] ?? ($entity['url'] ?? '')));
				$phrase = trim((string) ($item['phrase'] ?? ($entity['titlo_phrase'] ?? $entity['phrase'] ?? '')));
				if ($phrase === '') {
					$phrase = $entityType === 'S'
						? CatalogRepository::getSectionPhrase($id)
						: CatalogRepository::getElementPhrase($id);
				}
				if ($url === '') {
					throw new \InvalidArgumentException('url empty');
				}
				if ($phrase === '') {
					throw new \InvalidArgumentException('no phrase');
				}
				self::enqueue($entityType, $id, $url, $phrase, $opts);
				$runMode = self::normalizeRunMode((string) ($opts['run_mode'] ?? self::MODE_FULL));
				if ($runMode !== self::MODE_ANALYZE_ONLY) {
					if ($entityType === 'S') {
						CatalogRepository::clearSectionAutoAt($id);
					} else {
						CatalogRepository::clearElementAutoAt($id);
					}
				}
				$queued++;
			} catch (\Throwable $e) {
				$errors[$id] = $e->getMessage();
			}
		}
		return [
			'ok' => $queued > 0,
			'batch_key' => $batchKey,
			'queued' => $queued,
			'errors' => $errors,
		];
	}

	/**
	 * Вернуть выбранные задания в очередь (с шага analyze).
	 * Режим и политика берутся из $opts (панель запуска).
	 *
	 * @param int[] $ids
	 * @param array{
	 *   run_mode?:string,existing_policy?:string,
	 *   prompt_detail_id?:int,prompt_preview_id?:int,gen_preview?:bool,
	 *   tlp_missing_limit?:int,tlp_diff_limit?:int
	 * } $opts
	 * @return array{ok:bool,requeued:int,ids:int[],error?:string}
	 */
	/**
	 * Исправить фразу упавшего задания (в UF товара/категории и в строке очереди) и перепоставить
	 * с теми же режимом/промптами/поисковиком.
	 *
	 * @return array{ok:bool,phrase?:string,error?:string}
	 */
	public static function fixPhraseAndRequeue(int $queueId, string $phrase): array
	{
		self::ensureSchema();
		global $DB;
		$row = self::findById($queueId);
		if (!$row) {
			return ['ok' => false, 'error' => 'задание не найдено'];
		}
		if ((string) $row['STATUS'] !== self::STATUS_FAILED) {
			return ['ok' => false, 'error' => 'править фразу можно только у задания с ошибкой'];
		}
		$phrase = trim(preg_replace('/\s+/u', ' ', $phrase) ?? '');
		$len = mb_strlen($phrase);
		if ($phrase === '') {
			return ['ok' => false, 'error' => 'фраза пустая'];
		}
		if ($len > self::ANALYSIS_PHRASE_MAX) {
			return ['ok' => false, 'error' => 'фраза ' . $len . ' зн., нужно не больше ' . self::ANALYSIS_PHRASE_MAX];
		}
		$etype = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		$eid = (int) $row['ENTITY_ID'];
		$saved = $etype === 'S'
			? CatalogRepository::saveSectionPhrase($eid, $phrase)
			: CatalogRepository::saveElementPhrase($eid, $phrase);
		if (!$saved) {
			return ['ok' => false, 'error' => 'не удалось сохранить фразу'];
		}
		$stored = $etype === 'S' ? CatalogRepository::getSectionPhrase($eid) : CatalogRepository::getElementPhrase($eid);
		if ($stored !== '' && mb_strlen($stored) <= self::ANALYSIS_PHRASE_MAX) {
			$phrase = $stored;
		}
		$DB->Query("UPDATE titlo_relevance_queue SET PHRASE = '" . $DB->ForSql($phrase) . "' WHERE ID = " . (int) $queueId);
		$res = self::requeueByIds([$queueId], [
			'entity_type' => $etype,
			'run_mode' => (string) ($row['RUN_MODE'] ?? self::MODE_FULL),
			'existing_policy' => (string) ($row['EXISTING_POLICY'] ?? self::POLICY_OVERWRITE),
		]);
		if (empty($res['ok'])) {
			$err = $res['errors'][$queueId] ?? ($res['error'] ?? 'не удалось перепоставить');
			return ['ok' => false, 'phrase' => $phrase, 'error' => 'фраза сохранена, но задание не перезапущено: ' . $err];
		}

		return ['ok' => true, 'phrase' => $phrase];
	}

	public static function requeueByIds(array $ids, array $opts = []): array
	{
		self::ensureSchema();
		global $DB;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if ($ids === []) {
			return ['ok' => false, 'requeued' => 0, 'ids' => [], 'error' => 'nothing_selected'];
		}

		$now = self::now();
		$runMode = self::normalizeRunMode((string) ($opts['run_mode'] ?? self::MODE_FULL));
		$policy = isset($opts['existing_policy']) ? strtolower((string) $opts['existing_policy']) : '';
		if ($policy !== self::POLICY_SKIP) {
			$policy = self::POLICY_OVERWRITE;
		}
		if ($runMode === self::MODE_REFINE) {
			$policy = self::POLICY_OVERWRITE;
		}

		$in = implode(',', $ids);
		$allowed = "'" . self::STATUS_FAILED . "','" . self::STATUS_SKIPPED . "','"
			. self::STATUS_DONE . "','" . self::STATUS_QUEUED . "','" . self::STATUS_CANCELLED . "'";
		$typeFilter = '';
		$wantType = strtoupper(trim((string) ($opts['entity_type'] ?? '')));
		if ($wantType === 'S' || $wantType === 'E') {
			$typeFilter = " AND ENTITY_TYPE = '" . $DB->ForSql($wantType) . "'";
		}
		$entityIdsE = [];
		$entityIdsS = [];
		$candidates = [];
		$res = $DB->Query("
			SELECT ID, ENTITY_TYPE, ENTITY_ID FROM titlo_relevance_queue
			WHERE ID IN ({$in}) AND STATUS IN ({$allowed})" . $typeFilter . '
		');
		while ($row = $res->Fetch()) {
			$candidates[] = $row;
			$etype = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
			$eid = (int) $row['ENTITY_ID'];
			if ($etype === 'S') {
				$entityIdsS[] = $eid;
			} else {
				$entityIdsE[] = $eid;
			}
		}
		if ($candidates === []) {
			return ['ok' => false, 'requeued' => 0, 'ids' => [], 'error' => 'nothing_to_requeue'];
		}

		$scoresE = $runMode === self::MODE_REFINE
			? WorkHistory::mapLatestScores(array_unique($entityIdsE), 'E')
			: [];
		$scoresS = $runMode === self::MODE_REFINE
			? WorkHistory::mapLatestScores(array_unique($entityIdsS), 'S')
			: [];

		$activeE = self::activeByEntityIds(array_unique($entityIdsE), 'E');
		$activeS = self::activeByEntityIds(array_unique($entityIdsS), 'S');
		$excludedS = self::excludedSectionIds($entityIdsS);
		$claimedEntityE = [];
		$claimedEntityS = [];

		$okIds = [];
		$okEntityIdsE = [];
		$okEntityIdsS = [];
		$errors = [];
		foreach ($candidates as $row) {
			$qid = (int) $row['ID'];
			$etype = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
			$eid = (int) $row['ENTITY_ID'];
			if ($etype === 'S' && isset($excludedS[$eid])) {
				$errors[$qid] = self::ERROR_SECTION_EXCLUDED;
				continue;
			}
			$claimed = $etype === 'S' ? $claimedEntityS : $claimedEntityE;
			if (isset($claimed[$eid])) {
				$errors[$qid] = 'уже есть активная задача в очереди';
				continue;
			}
			$activeMap = $etype === 'S' ? $activeS : $activeE;
			if (isset($activeMap[$eid])) {
				$activeId = (int) ($activeMap[$eid]['id'] ?? $activeMap[$eid]['ID'] ?? 0);
				if ($activeId > 0 && $activeId !== $qid) {
					$errors[$qid] = 'уже есть активная задача в очереди';
					continue;
				}
			}
			$historyId = 0;
			$workId = 0;
			$step = self::STEP_ANALYZE;
			$histSql = 'NULL';
			$workSql = 'NULL';
			if ($runMode === self::MODE_REFINE) {
				$score = $etype === 'S'
					? ($scoresS[$eid] ?? null)
					: ($scoresE[$eid] ?? null);
				$historyId = (int) ($score['history_id'] ?? 0);
				$workId = (int) ($score['work_id'] ?? 0);
				if ($historyId <= 0) {
					$errors[$qid] = 'нет прошлого анализа (history_id)';
					continue;
				}
				$step = self::STEP_GENERATE;
				$histSql = (string) (int) $historyId;
				$workSql = $workId > 0 ? (string) (int) $workId : 'NULL';
			}

			$sets = [
				"STATUS = '" . self::STATUS_QUEUED . "'",
				"STEP = '" . $DB->ForSql($step) . "'",
				'ANALYSIS_ID = NULL',
				'HISTORY_ID = ' . $histSql,
				'GEN_RECORD_ID = NULL',
				'GEN_PREVIEW_RECORD_ID = NULL',
				'WORK_HISTORY_ID = ' . $workSql,
				'DETAIL_TEXT = NULL',
				'PREVIEW_TEXT = NULL',
				'ERROR = NULL',
				"WORKER_TOKEN = ''",
				'LEASE_UNTIL = NULL',
				"UPDATED_AT = '" . $DB->ForSql($now) . "'",
				"RUN_MODE = '" . $DB->ForSql($runMode) . "'",
				"EXISTING_POLICY = '" . $DB->ForSql($policy) . "'",
			];
			if (array_key_exists('prompt_detail_id', $opts)) {
				$ptype = $etype === 'S' ? Prompts::TYPE_CATEGORY : Prompts::TYPE_DETAIL;
				try {
					$pd = Prompts::resolveEnqueuePromptId(
						$ptype,
						(int) $opts['prompt_detail_id'],
						$runMode
					);
					$sets[] = 'PROMPT_DETAIL_ID = ' . (int) $pd;
				} catch (\InvalidArgumentException $e) {
					$errors[$qid] = $e->getMessage();
					continue;
				}
			}
			if (array_key_exists('gen_preview', $opts)) {
				$sets[] = "GEN_PREVIEW = '" . (!empty($opts['gen_preview']) ? 'Y' : 'N') . "'";
			}
			if (array_key_exists('prompt_preview_id', $opts)) {
				if (!empty($opts['gen_preview']) && $etype === 'E') {
					try {
						$pp = Prompts::resolveEnqueuePromptId(
							Prompts::TYPE_PREVIEW,
							(int) $opts['prompt_preview_id'],
							$runMode
						);
						$sets[] = 'PROMPT_PREVIEW_ID = ' . (int) $pp;
					} catch (\InvalidArgumentException $e) {
						$errors[$qid] = $e->getMessage();
						continue;
					}
				} else {
					$sets[] = 'PROMPT_PREVIEW_ID = ' . (int) $opts['prompt_preview_id'];
				}
			}
			if (array_key_exists('tlp_missing_limit', $opts)) {
				$miss = max(0, min(500, (int) $opts['tlp_missing_limit']));
				$sets[] = 'TLP_MISSING_LIMIT = ' . $miss;
			}
			if (array_key_exists('tlp_diff_limit', $opts)) {
				$diff = max(0, min(200, (int) $opts['tlp_diff_limit']));
				$sets[] = 'TLP_DIFF_LIMIT = ' . $diff;
			}
			if (array_key_exists('engine', $opts) || array_key_exists('region', $opts) || array_key_exists('top', $opts)) {
				$analysis = Config::analysisParamsFromOpts($opts);
				$sets[] = "ANALYSIS_ENGINE = '" . $DB->ForSql($analysis['engine']) . "'";
				$sets[] = "ANALYSIS_REGION = '" . $DB->ForSql($analysis['region']) . "'";
				$sets[] = 'ANALYSIS_TOP = ' . (int) $analysis['top'];
			}
			$DB->Query(
				'UPDATE titlo_relevance_queue SET ' . implode(', ', $sets)
				. ' WHERE ID = ' . $qid
				. ' AND STATUS IN (' . $allowed . ')'
			);
			if (self::affectedRows() < 1) {
				$errors[$qid] = 'статус уже изменился (нельзя перепоставить)';
				continue;
			}
			$okIds[] = $qid;
			if ($etype === 'S') {
				$okEntityIdsS[] = $eid;
				$claimedEntityS[$eid] = $qid;
				$activeS[$eid] = ['id' => $qid];
			} else {
				$okEntityIdsE[] = $eid;
				$claimedEntityE[$eid] = $qid;
				$activeE[$eid] = ['id' => $qid];
			}
		}

		if ($okIds === []) {
			return [
				'ok' => false,
				'requeued' => 0,
				'ids' => [],
				'error' => $errors !== [] ? implode('; ', array_slice($errors, 0, 5)) : 'nothing_to_requeue',
				'errors' => $errors,
			];
		}

		if ($runMode !== self::MODE_ANALYZE_ONLY) {
			foreach (array_unique($okEntityIdsE) as $eid) {
				if ($eid > 0) {
					CatalogRepository::clearElementAutoAt($eid);
				}
			}
			foreach (array_unique($okEntityIdsS) as $eid) {
				if ($eid > 0) {
					CatalogRepository::clearSectionAutoAt($eid);
				}
			}
		}

		return [
			'ok' => true,
			'requeued' => count($okIds),
			'ids' => $okIds,
			'errors' => $errors,
		];
	}

	/**
	 * Вернуть failed (и опционально skipped) в queued с шага analyze.
	 *
	 * @param array{include_skipped?:bool,run_mode?:string,existing_policy?:string} $opts
	 * @return array{ok:bool,requeued:int,ids:int[]}
	 */
	public static function requeueFailed(array $opts = []): array
	{
		self::ensureSchema();
		global $DB;
		$includeSkipped = !empty($opts['include_skipped']);
		$statuses = "'" . self::STATUS_FAILED . "'";
		if ($includeSkipped) {
			$statuses .= ",'" . self::STATUS_SKIPPED . "'";
		}
		$typeFilter = '';
		$wantType = strtoupper(trim((string) ($opts['entity_type'] ?? '')));
		if ($wantType === 'S' || $wantType === 'E') {
			$typeFilter = " AND ENTITY_TYPE = '" . $DB->ForSql($wantType) . "'";
		}
		$limit = max(1, min(500, (int) ($opts['limit'] ?? 200)));
		$ids = [];
		$res = $DB->Query("
			SELECT ID FROM titlo_relevance_queue
			WHERE STATUS IN ({$statuses})" . $typeFilter . '
			ORDER BY ID ASC
			LIMIT ' . (int) $limit . '
		');
		while ($row = $res->Fetch()) {
			$ids[] = (int) $row['ID'];
		}
		if ($ids === []) {
			return ['ok' => true, 'requeued' => 0, 'ids' => []];
		}
		$resumed = [];
		try {
			$resumed = self::resumeFinishedInCabinet(new ApiClient(), $ids, count($ids));
		} catch (\Throwable $e) {
		}
		$ids = array_values(array_diff($ids, $resumed));
		if ($ids === []) {
			return ['ok' => true, 'requeued' => 0, 'ids' => [], 'resumed' => count($resumed)];
		}
		$res = self::requeueByIds($ids, $opts);
		$res['resumed'] = count($resumed);
		return $res;
	}

	/**
	 * Снять задания с очереди (ещё не взяты воркером).
	 * Только STATUS_QUEUED — running не трогаем (уже в работе).
	 *
	 * @param int[] $ids
	 * @param array{entity_type?:string} $opts
	 * @return array{ok:bool,cancelled:int,ids:int[],skipped:int,error?:string}
	 */
	public static function cancelByIds(array $ids, array $opts = []): array
	{
		self::ensureSchema();
		global $DB;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if ($ids === []) {
			return ['ok' => false, 'cancelled' => 0, 'ids' => [], 'skipped' => 0, 'error' => 'nothing_selected'];
		}

		$typeFilter = '';
		$wantType = strtoupper(trim((string) ($opts['entity_type'] ?? '')));
		if ($wantType === 'S' || $wantType === 'E') {
			$typeFilter = " AND ENTITY_TYPE = '" . $DB->ForSql($wantType) . "'";
		}

		// Снять можно «в очереди» (ещё не стартовали) и «ошибка» (не перезапускать).
		$cancelable = "'" . self::STATUS_QUEUED . "','" . self::STATUS_FAILED . "'";
		$okIds = [];
		$skipped = 0;
		$now = self::now();
		foreach ($ids as $id) {
			$DB->Query("
				UPDATE titlo_relevance_queue SET
					STATUS = '" . self::STATUS_CANCELLED . "',
					ERROR = '" . $DB->ForSql('cancelled_by_user') . "',
					WORKER_TOKEN = '',
					LEASE_UNTIL = NULL,
					UPDATED_AT = '" . $DB->ForSql($now) . "'
				WHERE ID = " . (int) $id . '
				  AND STATUS IN (' . $cancelable . ')' . $typeFilter . '
			');
			if (self::affectedRows() > 0) {
				$okIds[] = $id;
			} else {
				$skipped++;
			}
		}

		if ($okIds === []) {
			return [
				'ok' => false,
				'cancelled' => 0,
				'ids' => [],
				'skipped' => $skipped,
				'error' => 'nothing_to_cancel',
			];
		}

		return [
			'ok' => true,
			'cancelled' => count($okIds),
			'ids' => $okIds,
			'skipped' => $skipped,
		];
	}

	public const ERROR_SECTION_EXCLUDED = 'категория исключена из автопроработки';
	public const ERROR_ELEMENT_EXCLUDED = 'товар исключён из автопроработки';

	/**
	 * Старые «ошибки» по сущности, у которой есть более новое задание, — снять (не висят в журнале
	 * и не мешают «Запустить выбранные»). Пустой $entityIds = по всей таблице.
	 *
	 * @param int[] $entityIds
	 */
	public static function supersedeFailed(string $entityType = '', array $entityIds = []): int
	{
		self::ensureSchema();
		global $DB;
		$where = "o.STATUS = '" . self::STATUS_FAILED . "'";
		$entityType = strtoupper($entityType);
		if ($entityType === 'S' || $entityType === 'E') {
			$where .= " AND o.ENTITY_TYPE = '" . $entityType . "'";
		}
		$entityIds = array_values(array_filter(array_map('intval', $entityIds)));
		if ($entityIds !== []) {
			$where .= ' AND o.ENTITY_ID IN (' . implode(',', $entityIds) . ')';
		}
		$DB->Query("
			UPDATE titlo_relevance_queue o
			JOIN (
				SELECT ENTITY_TYPE, ENTITY_ID, MAX(ID) AS LAST_ID
				FROM titlo_relevance_queue
				GROUP BY ENTITY_TYPE, ENTITY_ID
			) n ON n.ENTITY_TYPE = o.ENTITY_TYPE AND n.ENTITY_ID = o.ENTITY_ID AND n.LAST_ID > o.ID
			SET o.STATUS = '" . self::STATUS_CANCELLED . "',
				o.ERROR = CONCAT('заменено заданием №', n.LAST_ID),
				o.WORKER_TOKEN = '',
				o.LEASE_UNTIL = NULL,
				o.UPDATED_AT = '" . $DB->ForSql(self::now()) . "'
			WHERE " . $where
		);

		return self::affectedRows();
	}

	/**
	 * @param int[] $sectionIds
	 * @return array<int, true> ID категорий с UF_TITLO_AUTO_SKIP = 1
	 */
	public static function excludedSectionIds(array $sectionIds): array
	{
		$sectionIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));
		if ($sectionIds === []) {
			return [];
		}
		global $DB;
		$uts = 'b_uts_iblock_' . (int) Config::iblockId() . '_section';
		$res = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID IN (' . implode(',', $sectionIds) . ')'
			. ' AND COALESCE(' . UserFields::AUTO_SKIP_FIELD . ', 0) = 1');
		$out = [];
		while ($row = $res->Fetch()) {
			$out[(int) $row['VALUE_ID']] = true;
		}

		return $out;
	}

	/**
	 * Снять с очереди задания исключённых категорий («в очереди» и «ошибка»; running доработают сами).
	 *
	 * @param int[] $sectionIds
	 */
	public static function cancelForExcludedSections(array $sectionIds): int
	{
		self::ensureSchema();
		$ids = array_keys(self::excludedSectionIds($sectionIds));
		if ($ids === []) {
			return 0;
		}
		global $DB;
		$DB->Query("
			UPDATE titlo_relevance_queue SET
				STATUS = '" . self::STATUS_CANCELLED . "',
				ERROR = '" . $DB->ForSql(self::ERROR_SECTION_EXCLUDED) . "',
				WORKER_TOKEN = '',
				LEASE_UNTIL = NULL,
				UPDATED_AT = '" . $DB->ForSql(self::now()) . "'
			WHERE ENTITY_TYPE = 'S' AND ENTITY_ID IN (" . implode(',', $ids) . ")
			  AND STATUS IN ('" . self::STATUS_QUEUED . "','" . self::STATUS_FAILED . "')
		");

		return self::affectedRows();
	}

	/**
	 * Снять с очереди задания исключённых товаров.
	 *
	 * @param int[] $elementIds
	 */
	public static function cancelForExcludedElements(array $elementIds): int
	{
		self::ensureSchema();
		$ids = array_values(array_unique(array_filter(array_map('intval', $elementIds))));
		if ($ids === []) {
			return 0;
		}
		$skip = [];
		foreach ($ids as $id) {
			if (UserFields::isElementAutoSkipped($id)) {
				$skip[] = $id;
			}
		}
		if ($skip === []) {
			return 0;
		}
		global $DB;
		$DB->Query("
			UPDATE titlo_relevance_queue SET
				STATUS = '" . self::STATUS_CANCELLED . "',
				ERROR = '" . $DB->ForSql(self::ERROR_ELEMENT_EXCLUDED) . "',
				WORKER_TOKEN = '',
				LEASE_UNTIL = NULL,
				UPDATED_AT = '" . $DB->ForSql(self::now()) . "'
			WHERE ENTITY_TYPE = 'E' AND ENTITY_ID IN (" . implode(',', $skip) . ")
			  AND STATUS IN ('" . self::STATUS_QUEUED . "','" . self::STATUS_FAILED . "')
		");

		return self::affectedRows();
	}

	/** Сколько заданий одного типа (товар/категория) крутить параллельно. Только этот сайт (модуль vilmed). */
	public const CONCURRENCY = 8;

	/** Лимит фразы в API анализа кабинета («phrase is required (max 50 chars)»). */
	public const ANALYSIS_PHRASE_MAX = 50;

	/**
	 * Следующая задача: queued или running (продолжение шага).
	 *
	 * @return array|null
	 */
	public static function nextWorkable(string $entityType = '')
	{
		$rows = self::listWorkable(1, $entityType);
		return $rows[0] ?? null;
	}

	/**
	 * До $limit заданий одного типа (или всех, если $entityType пуст):
	 * сначала running, затем добор из queued.
	 *
	 * @return array<int, array>
	 */
	public static function listWorkable(int $limit = 2, string $entityType = ''): array
	{
		self::ensureSchema();
		if ($limit < 1) {
			$limit = 1;
		}
		if ($limit > 10) {
			$limit = 10;
		}
		$entityType = strtoupper(trim($entityType));
		$typeSql = '';
		if ($entityType === 'S' || $entityType === 'E') {
			global $DB;
			$typeSql = " AND ENTITY_TYPE = '" . $DB->ForSql($entityType) . "'";
		}
		global $DB;
		$out = [];
		$seen = [];

		$runningStatus = self::STATUS_RUNNING;
		$res = $DB->Query(
			"SELECT * FROM titlo_relevance_queue
			WHERE STATUS = '" . $DB->ForSql($runningStatus) . "'" . $typeSql . '
			ORDER BY (POLLED_AT IS NULL) DESC, POLLED_AT ASC, ID ASC
			LIMIT ' . (int) $limit
		);
		while ($row = $res->Fetch()) {
			$id = (int) ($row['ID'] ?? 0);
			if ($id <= 0 || isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			$out[] = $row;
		}

		$need = $limit - count($out);
		if ($need > 0) {
			$queuedStatus = self::STATUS_QUEUED;
			$res = $DB->Query(
				"SELECT * FROM titlo_relevance_queue
				WHERE STATUS = '" . $DB->ForSql($queuedStatus) . "'" . $typeSql . '
				ORDER BY ID ASC
				LIMIT ' . (int) $need
			);
			while ($row = $res->Fetch()) {
				$id = (int) ($row['ID'] ?? 0);
				if ($id <= 0 || isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * @deprecated use nextWorkable
	 * @return array|null
	 */
	public static function nextQueued()
	{
		self::ensureSchema();
		global $DB;
		$res = $DB->Query("
			SELECT * FROM titlo_relevance_queue
			WHERE STATUS = '" . self::STATUS_QUEUED . "'
			ORDER BY ID ASC
			LIMIT 1
		");
		$row = $res->Fetch();
		return $row ?: null;
	}

	/**
	 * @return array|null raw DB row
	 */
	public static function findById(int $id): ?array
	{
		self::ensureSchema();
		$id = (int) $id;
		if ($id <= 0) {
			return null;
		}
		global $DB;
		$row = $DB->Query('SELECT * FROM titlo_relevance_queue WHERE ID = ' . $id . ' LIMIT 1')->Fetch();

		return $row ?: null;
	}

	/**
	 * @param array{expect_status?:string,expect_step?:string} $extra
	 * @return bool false если строка уже в другом статусе/шаге (CAS miss)
	 */
	public static function mark(int $id, string $status, array $extra = []): bool
	{
		self::ensureSchema();
		global $DB;
		$now = self::now();
		$sets = [
			"STATUS = '" . $DB->ForSql($status) . "'",
			"UPDATED_AT = '" . $DB->ForSql($now) . "'",
		];
		if ($status === self::STATUS_RUNNING) {
			$sets[] = "LEASE_UNTIL = '" . $DB->ForSql(self::leaseUntilTs()) . "'";
		} elseif ($status === self::STATUS_DONE
			|| $status === self::STATUS_FAILED
			|| $status === self::STATUS_SKIPPED
			|| $status === self::STATUS_CANCELLED
			|| $status === self::STATUS_QUEUED) {
			$sets[] = "WORKER_TOKEN = ''";
			$sets[] = 'LEASE_UNTIL = NULL';
		}
		$map = [
			'STEP' => 'STEP',
			'HISTORY_ID' => 'HISTORY_ID',
			'ANALYSIS_ID' => 'ANALYSIS_ID',
			'GEN_RECORD_ID' => 'GEN_RECORD_ID',
			'GEN_PREVIEW_RECORD_ID' => 'GEN_PREVIEW_RECORD_ID',
			'GEN_ATTEMPTS' => 'GEN_ATTEMPTS',
			'GEN_STARTED_AT' => 'GEN_STARTED_AT',
			'DETAIL_TEXT' => 'DETAIL_TEXT',
			'PREVIEW_TEXT' => 'PREVIEW_TEXT',
			'WORK_HISTORY_ID' => 'WORK_HISTORY_ID',
			'ERROR' => 'ERROR',
		];
		$expectStatus = isset($extra['expect_status']) ? (string) $extra['expect_status'] : '';
		$expectStep = isset($extra['expect_step']) ? (string) $extra['expect_step'] : '';
		unset($extra['expect_status'], $extra['expect_step']);
		foreach ($map as $key => $col) {
			if (!array_key_exists($key, $extra)) {
				continue;
			}
			$val = $extra[$key];
			if ($val === null) {
				$sets[] = $col . ' = NULL';
			} elseif (in_array($col, ['HISTORY_ID', 'GEN_RECORD_ID', 'GEN_PREVIEW_RECORD_ID', 'WORK_HISTORY_ID', 'GEN_ATTEMPTS'], true)) {
				$sets[] = $col . ' = ' . (int) $val;
			} else {
				$sets[] = $col . " = '" . $DB->ForSql((string) $val) . "'";
			}
		}
		$where = 'ID = ' . (int) $id;
		if ($expectStatus !== '') {
			$where .= " AND STATUS = '" . $DB->ForSql($expectStatus) . "'";
		}
		if ($expectStep !== '') {
			$where .= " AND STEP = '" . $DB->ForSql($expectStep) . "'";
		}
		$DB->Query('UPDATE titlo_relevance_queue SET ' . implode(', ', $sets) . ' WHERE ' . $where);
		if ($expectStatus !== '' || $expectStep !== '') {
			return self::affectedRows() > 0;
		}

		return true;
	}

	/**
	 * Пометка к running-заданию без сдвига UPDATED_AT (от него считается таймаут шага).
	 */
	public static function note(int $id, ?string $text): void
	{
		global $DB;
		$DB->Query('UPDATE titlo_relevance_queue SET ERROR = '
			. ($text === null ? 'NULL' : "'" . $DB->ForSql(mb_substr($text, 0, 500)) . "'")
			. ' WHERE ID = ' . (int) $id . " AND STATUS = '" . self::STATUS_RUNNING . "'");
	}

	/**
	 * Задание стоит в очереди кабинета: UPDATED_AT = сейчас (отсчёт WAIT_MAX_SEC начнётся,
	 * когда кабинет возьмёт его в работу) + пометка.
	 */
	public static function touchWaiting(int $id, string $text): void
	{
		global $DB;
		$DB->Query("UPDATE titlo_relevance_queue SET UPDATED_AT = '" . $DB->ForSql(self::now()) . "', ERROR = '"
			. $DB->ForSql(mb_substr($text, 0, 500)) . "'"
			. ' WHERE ID = ' . (int) $id . " AND STATUS = '" . self::STATUS_RUNNING . "'");
	}

	/** Опрос по кругу: listWorkable берёт running с самым старым POLLED_AT. */
	public static function markPolled(int $id): void
	{
		global $DB;
		$DB->Query("UPDATE titlo_relevance_queue SET POLLED_AT = '" . $DB->ForSql(self::now()) . "' WHERE ID = " . (int) $id);
	}

	/** Шаги ожидания, на которых задание можно продолжить по ID в кабинете. */
	protected const RESUMABLE_STEPS = [
		self::STEP_WAIT_ANALYSIS => 'ANALYSIS_ID',
		self::STEP_WAIT_RECHECK => 'ANALYSIS_ID',
		self::STEP_WAIT_GENERATE => 'GEN_RECORD_ID',
		self::STEP_WAIT_GENERATE_PREVIEW => 'GEN_PREVIEW_RECORD_ID',
	];

	/**
	 * Упавшие на ожидании задания, которые кабинет потом всё же доделал (или ещё держит в очереди),
	 * — продолжить с того же шага (без нового анализа).
	 *
	 * @param int[] $onlyIds пусто = за последние 14 дней
	 * @return int[] продолженные ID
	 */
	public static function resumeFinishedInCabinet(ApiClient $client, array $onlyIds = [], int $limit = 80): array
	{
		self::ensureSchema();
		global $DB;
		$steps = "'" . implode("','", array_keys(self::RESUMABLE_STEPS)) . "'";
		$where = "STATUS = '" . self::STATUS_FAILED . "' AND STEP IN ({$steps})";
		$onlyIds = array_values(array_filter(array_map('intval', $onlyIds)));
		$where .= $onlyIds !== []
			? ' AND ID IN (' . implode(',', $onlyIds) . ')'
			: ' AND UPDATED_AT > NOW() - INTERVAL 14 DAY';
		$res = $DB->Query('SELECT * FROM titlo_relevance_queue WHERE ' . $where . ' ORDER BY UPDATED_AT DESC LIMIT ' . max(1, $limit));
		$resumed = [];
		while ($row = $res->Fetch()) {
			$step = (string) $row['STEP'];
			$col = self::RESUMABLE_STEPS[$step];
			$remoteId = trim((string) ($row[$col] ?? ''));
			if ($remoteId === '' || $remoteId === '0') {
				continue;
			}
			try {
				$st = $col === 'ANALYSIS_ID'
					? (string) ($client->getAnalysis($remoteId)['status'] ?? '')
					: (string) ($client->getGenerate((int) $remoteId)['status'] ?? '');
			} catch (\Throwable $e) {
				continue;
			}
			// Только ошибки ожидания/таймаута — не трогаем фейлы валидации ответа, API и т.п.
			if (!self::isLocalWaitTimeout((string) ($row['ERROR'] ?? ''))) {
				continue;
			}
			$finished = $st === 'done' || $st === 'completed';
			// Кабинет ещё держит задание (очередь medium и т.п.) — снова ждать
			$stillInCabinet = Agent::isRemoteWaitingStatus($st) || $st === 'running' || $st === 'processing';
			if (!$finished && !$stillInCabinet) {
				continue;
			}
			$qid = (int) $row['ID'];
			if (!self::mark($qid, self::STATUS_RUNNING, [
				'STEP' => $step,
				'ERROR' => null,
				'expect_status' => self::STATUS_FAILED,
			])) {
				continue;
			}
			// Свежий CREATED_AT/GEN_STARTED_AT: иначе ожидание сразу снова упрётся в старый потолок
			if ($stillInCabinet) {
				$now = $DB->ForSql(self::now());
				$DB->Query("UPDATE titlo_relevance_queue SET CREATED_AT = '{$now}', GEN_STARTED_AT = '{$now}', GEN_ATTEMPTS = 0 WHERE ID = " . $qid);
			}
			$resumed[] = $qid;
		}
		return $resumed;
	}

	protected static function isLocalWaitTimeout(string $err): bool
	{
		$needles = [
			'завис',
			'Генерация зависла',
			'не взял задание',
			'очереди кабинета',
			'ждёт в очереди кабинета',
		];
		foreach ($needles as $needle) {
			if (mb_strpos($err, $needle) !== false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Журнал очереди с пагинацией и фильтрами (новые сверху).
	 *
	 * @param array{
	 *   status?:string,run_mode?:string,engine?:string,top?:int|string,q?:string
	 * } $filters
	 * @return array{items:array,active:int,counts:array,total:int,page:int,page_size:int,pages:int,filters:array}
	 */
	public static function listRecent(int $limit = 50, string $batchKey = '', string $entityType = '', int $page = 1, array $filters = []): array
	{
		self::ensureSchema();
		global $DB;
		$pageSize = max(1, min(100, $limit));
		$page = max(1, $page);
		$where = [];
		if ($batchKey !== '') {
			$where[] = "BATCH_KEY = '" . $DB->ForSql($batchKey) . "'";
		}
		$entityType = strtoupper(trim($entityType));
		if ($entityType === 'S' || $entityType === 'E') {
			$where[] = "ENTITY_TYPE = '" . $DB->ForSql($entityType) . "'";
		}

		$status = strtolower(trim((string) ($filters['status'] ?? '')));
		$allowedStatus = [
			self::STATUS_QUEUED,
			self::STATUS_RUNNING,
			self::STATUS_DONE,
			self::STATUS_FAILED,
			self::STATUS_SKIPPED,
			self::STATUS_CANCELLED,
		];
		if ($status !== '' && in_array($status, $allowedStatus, true)) {
			$where[] = "STATUS = '" . $DB->ForSql($status) . "'";
		} else {
			$status = '';
		}

		$runMode = strtolower(trim((string) ($filters['run_mode'] ?? '')));
		if ($runMode !== '' && in_array($runMode, [self::MODE_FULL, self::MODE_ANALYZE_ONLY, self::MODE_REFINE], true)) {
			$where[] = "RUN_MODE = '" . $DB->ForSql($runMode) . "'";
		} else {
			$runMode = '';
		}

		$engine = strtolower(trim((string) ($filters['engine'] ?? '')));
		if ($engine === 'yandex' || $engine === 'google') {
			$where[] = "ANALYSIS_ENGINE = '" . $DB->ForSql($engine) . "'";
		} elseif ($engine === 'none') {
			$where[] = "(ANALYSIS_ENGINE = '' OR ANALYSIS_ENGINE IS NULL)";
			$engine = 'none';
		} else {
			$engine = '';
		}

		$topRaw = $filters['top'] ?? '';
		$top = is_numeric($topRaw) ? (int) $topRaw : 0;
		if ($top > 0 && in_array($top, Config::analysisTopOptions(), true)) {
			$where[] = 'ANALYSIS_TOP = ' . $top;
		} else {
			$top = 0;
		}

		$q = trim((string) ($filters['q'] ?? ''));
		if ($q !== '') {
			if (preg_match('/^\d{1,12}$/', $q)) {
				$id = (int) $q;
				$where[] = '(ID = ' . $id . ' OR ENTITY_ID = ' . $id
					. " OR PHRASE LIKE '%" . $DB->ForSql($q) . "%'"
					. " OR CAST(HISTORY_ID AS CHAR) = '" . $DB->ForSql($q) . "')";
			} else {
				$where[] = "PHRASE LIKE '%" . Config::forLike($q) . "%'";
			}
		}

		$whereSql = $where === [] ? '1=1' : implode(' AND ', $where);
		$applied = [
			'status' => $status,
			'run_mode' => $runMode,
			'engine' => $engine,
			'top' => $top,
			'q' => $q,
		];

		$total = (int) ($DB->Query("SELECT COUNT(*) AS C FROM titlo_relevance_queue WHERE {$whereSql}")->Fetch()['C'] ?? 0);
		$pages = max(1, (int) ceil($total / $pageSize));
		if ($page > $pages) {
			$page = $pages;
		}
		$offset = ($page - 1) * $pageSize;

		$res = $DB->Query("
			SELECT * FROM titlo_relevance_queue
			WHERE {$whereSql}
			ORDER BY ID DESC
			LIMIT " . (int) $offset . ', ' . (int) $pageSize . '
		');
		$items = [];
		while ($row = $res->Fetch()) {
			$items[] = self::serializeRow($row);
		}

		$secIds = [];
		foreach ($items as $it) {
			if (($it['entity_type'] ?? '') === 'S') {
				$secIds[] = (int) $it['entity_id'];
			}
		}
		if ($secIds !== []) {
			$skipMap = self::excludedSectionIds($secIds);
			$noindexMap = IndexingControl::mapSectionNoindex($secIds);
			foreach ($items as &$it) {
				if (($it['entity_type'] ?? '') !== 'S') {
					continue;
				}
				$eid = (int) $it['entity_id'];
				$it['auto_skip'] = isset($skipMap[$eid]);
				$it['noindex'] = !empty($noindexMap[$eid]);
			}
			unset($it);
		}

		$counts = [
			'queued' => 0,
			'running' => 0,
			'done' => 0,
			'failed' => 0,
			'skipped' => 0,
			'cancelled' => 0,
		];
		$countWhere = ($entityType === 'S' || $entityType === 'E')
			? "WHERE ENTITY_TYPE = '" . $DB->ForSql($entityType) . "'"
			: '';
		$cres = $DB->Query('
			SELECT STATUS, COUNT(*) AS C FROM titlo_relevance_queue
			' . $countWhere . '
			GROUP BY STATUS
		');
		while ($c = $cres->Fetch()) {
			$st = (string) ($c['STATUS'] ?? '');
			if (isset($counts[$st])) {
				$counts[$st] = (int) ($c['C'] ?? 0);
			}
		}
		$active = $counts['queued'] + $counts['running'];

		return [
			'items' => $items,
			'active' => $active,
			'counts' => $counts,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'pages' => $pages,
			'filters' => $applied,
		];
	}

	/**
	 * Активные job по entity_id.
	 *
	 * @param int[] $entityIds
	 * @return array<int, array>
	 */
	public static function activeByEntityIds(array $entityIds, string $entityType = 'E'): array
	{
		self::ensureSchema();
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));
		if ($entityIds === []) {
			return [];
		}
		global $DB;
		$res = $DB->Query("
			SELECT * FROM titlo_relevance_queue
			WHERE ENTITY_TYPE = '" . $DB->ForSql($entityType) . "'
			  AND ENTITY_ID IN (" . implode(',', $entityIds) . ")
			  AND STATUS IN ('" . self::STATUS_QUEUED . "','" . self::STATUS_RUNNING . "')
			ORDER BY ID DESC
		");
		$out = [];
		while ($row = $res->Fetch()) {
			$eid = (int) $row['ENTITY_ID'];
			if (!isset($out[$eid])) {
				$out[$eid] = self::serializeRow($row);
			}
		}
		return $out;
	}

	/**
	 * @param array $row
	 * @return array
	 */
	public static function serializeRow(array $row): array
	{
		$entityId = (int) ($row['ENTITY_ID'] ?? 0);
		$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		$status = (string) ($row['STATUS'] ?? '');
		$step = (string) ($row['STEP'] ?? '');
		$runMode = (string) ($row['RUN_MODE'] ?? self::MODE_FULL);
		$policy = (string) ($row['EXISTING_POLICY'] ?? self::POLICY_OVERWRITE);
		$engine = strtolower(trim((string) ($row['ANALYSIS_ENGINE'] ?? '')));
		$region = trim((string) ($row['ANALYSIS_REGION'] ?? ''));
		$top = (int) ($row['ANALYSIS_TOP'] ?? 0);
		$engineLabel = $engine === 'google' ? 'Google' : ($engine === 'yandex' ? 'Яндекс' : '—');
		$regionLabel = $region !== ''
			? Config::analysisRegionLabel($region, $engine !== '' ? $engine : null)
			: '—';
		return [
			'id' => (int) ($row['ID'] ?? 0),
			'entity_type' => $entityType,
			'entity_id' => $entityId,
			'url' => (string) ($row['URL'] ?? ''),
			'phrase' => (string) ($row['PHRASE'] ?? ''),
			'status' => $status,
			'step' => $step,
			'status_label' => self::statusLabel($status),
			'step_label' => self::stepLabel($step),
			'result_label' => self::resultLabel($status, $step, $runMode, $policy),
			'run_mode' => $runMode,
			'run_mode_label' => self::runModeLabel($runMode),
			'engine' => $engine,
			'engine_label' => $engineLabel,
			'region' => $region,
			'region_label' => $regionLabel,
			'top' => $top > 0 ? $top : null,
			'top_label' => $top > 0 ? ('ТОП-' . $top) : '—',
			'history_id' => isset($row['HISTORY_ID']) && $row['HISTORY_ID'] !== null ? (int) $row['HISTORY_ID'] : null,
			'analysis_id' => $row['ANALYSIS_ID'] !== null && $row['ANALYSIS_ID'] !== '' ? (string) $row['ANALYSIS_ID'] : null,
			'gen_record_id' => isset($row['GEN_RECORD_ID']) && $row['GEN_RECORD_ID'] !== null ? (int) $row['GEN_RECORD_ID'] : null,
			'work_history_id' => isset($row['WORK_HISTORY_ID']) && $row['WORK_HISTORY_ID'] !== null ? (int) $row['WORK_HISTORY_ID'] : null,
			'batch_key' => (string) ($row['BATCH_KEY'] ?? ''),
			'existing_policy' => $policy,
			'gen_preview' => (($row['GEN_PREVIEW'] ?? 'N') === 'Y'),
			'error' => $row['ERROR'] !== null && $row['ERROR'] !== '' ? (string) $row['ERROR'] : null,
			'created_at' => (string) ($row['CREATED_AT'] ?? ''),
			'updated_at' => (string) ($row['UPDATED_AT'] ?? ''),
			'single_url' => 'titlo_relevance_single.php?lang=' . LANGUAGE_ID . '&ENTITY=' . $entityType . '&ID=' . $entityId,
		];
	}

	public static function statusLabel(string $status): string
	{
		$map = [
			self::STATUS_QUEUED => 'в очереди',
			self::STATUS_RUNNING => 'выполняется',
			self::STATUS_DONE => 'готово',
			self::STATUS_FAILED => 'ошибка',
			self::STATUS_SKIPPED => 'текст не писали',
			self::STATUS_CANCELLED => 'снято с очереди',
		];
		return $map[$status] ?? $status;
	}

	public static function stepLabel(string $step): string
	{
		$map = [
			self::STEP_ANALYZE => 'запуск анализа',
			self::STEP_WAIT_ANALYSIS => 'ожидание анализа',
			self::STEP_GENERATE => 'генерация описания',
			self::STEP_WAIT_GENERATE => 'ожидание описания',
			self::STEP_GENERATE_PREVIEW => 'генерация анонса',
			self::STEP_WAIT_GENERATE_PREVIEW => 'ожидание анонса',
			self::STEP_SAVE => 'сохранение',
			self::STEP_RECHECK => 'повторный анализ',
			self::STEP_WAIT_RECHECK => 'ожидание повторного анализа',
			self::STEP_DONE => 'готово',
		];
		return $map[$step] ?? $step;
	}

	/**
	 * Итог задания.
	 */
	public static function resultLabel(string $status, string $step, string $runMode, string $policy): string
	{
		if ($status === self::STATUS_FAILED) {
			$stepRu = self::stepLabel($step !== '' ? $step : self::STEP_ANALYZE);
			return 'Ошибка: ' . $stepRu;
		}
		if ($status === self::STATUS_CANCELLED) {
			return 'Снято с очереди';
		}
		if ($status === self::STATUS_QUEUED || $status === self::STATUS_RUNNING) {
			return self::stepLabel($step !== '' ? $step : self::STEP_ANALYZE);
		}
		if ($runMode === self::MODE_ANALYZE_ONLY && ($status === self::STATUS_DONE || $status === self::STATUS_SKIPPED)) {
			return 'Только анализ (текст не писали)';
		}
		if ($runMode === self::MODE_REFINE && $status === self::STATUS_DONE) {
			return 'Готово: повторная доработка';
		}
		if ($status === self::STATUS_SKIPPED && $policy === self::POLICY_SKIP) {
			return 'Текст не писали: описание уже было';
		}
		if ($status === self::STATUS_DONE) {
			return 'Готово: текст сохранён';
		}
		return self::statusLabel($status);
	}
}
