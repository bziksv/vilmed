<?php

namespace Titlo\Relevance;

use Bitrix\Main\Loader;

class Agent
{
	/** Сколько ждать анализ/генерацию, когда кабинет уже взял задание в работу (status=running). */
	public const WAIT_MAX_SEC = 3600;
	/**
	 * Пока задание стоит в очереди кабинета (status=queued, напр. группа medium) — это не зависание.
	 * Валим только если с создания задания прошло столько секунд.
	 * 7 суток: при большой пачке категорий/товаров кабинет может держать queued дольше 48 ч.
	 */
	public const WAIT_QUEUED_MAX_SEC = 604800;
	/** Генерация в pending дольше этого — кабинет её потерял, отправляем заново. */
	public const GEN_PENDING_MAX_SEC = 21600;
	/** Сколько раз перезапускать зависшую генерацию, прежде чем пометить ошибку. */
	public const GEN_RESUBMIT_MAX = 2;
	/** Статусы кабинета «ещё не начали обрабатывать». */
	protected const REMOTE_WAITING_STATUSES = ['queued', 'pending', 'waiting', 'new'];

	/**
	 * Bitrix agent: массовые фразы, затем очередь автопроработки.
	 */
	public static function run(): string
	{
		if (!Loader::includeModule('titlo.relevance') || !Loader::includeModule('iblock')) {
			return '\\Titlo\\Relevance\\Agent::run();';
		}

		PhraseBulk::ensureTables();
		BatchQueue::ensureSchema();

		// Несколько шагов за тик агента — иначе 5k будут идти сутками
		$phraseBusy = false;
		for ($i = 0; $i < 5; $i++) {
			$tick = PhraseBulk::tick();
			$batch = $tick['batch'] ?? null;
			if ($batch && ($batch['status'] ?? '') === PhraseBulk::BATCH_RUNNING) {
				$phraseBusy = true;
			}
			if (!$batch || ($batch['status'] ?? '') !== PhraseBulk::BATCH_RUNNING) {
				break;
			}
			if (empty($tick['processed'])) {
				break;
			}
		}
		// Пока крутится массовая генерация фраз — не блокируем агент sleep'ами релевантности
		if ($phraseBusy) {
			return '\\Titlo\\Relevance\\Agent::run();';
		}

		// Раз в 10 мин: упавшие по таймауту/5xx, которые кабинет потом доделал, — продолжить
		$lastResume = (int) Config::get('queue_resume_at', '0');
		if (time() - $lastResume > 600) {
			\Bitrix\Main\Config\Option::set(Config::MODULE_ID, 'queue_resume_at', (string) time());
			try {
				BatchQueue::resumeFinishedInCabinet(new ApiClient());
			} catch (\Throwable $e) {
			}
		}

		$rows = array_merge(
			BatchQueue::listWorkable(BatchQueue::CONCURRENCY, 'E'),
			BatchQueue::listWorkable(BatchQueue::CONCURRENCY, 'S')
		);
		foreach ($rows as $row) {
			try {
				self::tickQueueRow($row);
			} catch (\Throwable $e) {
				BatchQueue::mark((int) $row['ID'], BatchQueue::STATUS_FAILED, [
					'ERROR' => $e->getMessage(),
				]);
			}
		}

		return '\\Titlo\\Relevance\\Agent::run();';
	}

	/**
	 * Один тик state machine по строке очереди.
	 *
	 * @param array $row
	 */
	public static function tickQueueRow(array $row): void
	{
		$id = (int) $row['ID'];
		$status = (string) ($row['STATUS'] ?? '');

		if ($status !== BatchQueue::STATUS_QUEUED && $status !== BatchQueue::STATUS_RUNNING) {
			return;
		}
		if (!BatchQueue::tryWorkerLock($id)) {
			return;
		}

		try {
			BatchQueue::markPolled($id);
			// Актуальная строка после lock — иначе тик по устаревшему STEP/STATUS
			$fresh = BatchQueue::findById($id);
			if (!$fresh) {
				return;
			}
			$row = $fresh;
			$status = (string) ($row['STATUS'] ?? '');
			$step = (string) ($row['STEP'] ?? BatchQueue::STEP_ANALYZE);
			if ($status !== BatchQueue::STATUS_QUEUED && $status !== BatchQueue::STATUS_RUNNING) {
				return;
			}

			if ($status === BatchQueue::STATUS_QUEUED) {
				$etype = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
				$eid = (int) ($row['ENTITY_ID'] ?? 0);
				if ($etype === 'S' && BatchQueue::cancelForExcludedSections([$eid]) > 0) {
					return;
				}
				if ($etype === 'E' && BatchQueue::cancelForExcludedElements([$eid]) > 0) {
					return;
				}
				if (!BatchQueue::claim($id)) {
					return;
				}
				$fresh = BatchQueue::findById($id);
				if ($fresh) {
					$row = $fresh;
				}
				$runMode = BatchQueue::normalizeRunMode((string) ($row['RUN_MODE'] ?? BatchQueue::MODE_FULL));
				if ($runMode === BatchQueue::MODE_REFINE) {
					$historyId = (int) ($row['HISTORY_ID'] ?? 0);
					if ($historyId <= 0) {
						throw new \RuntimeException('нет прошлого анализа (history_id) для повторной доработки');
					}
					$step = BatchQueue::STEP_GENERATE;
					self::seedRefineBeforeScore($row, $historyId);
				} else {
					$step = BatchQueue::STEP_ANALYZE;
				}
				$row['STATUS'] = BatchQueue::STATUS_RUNNING;
				$row['STEP'] = $step;
				$row['UPDATED_AT'] = BatchQueue::now();
				if (!BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
					'STEP' => $step,
					'ERROR' => null,
					'expect_status' => BatchQueue::STATUS_RUNNING,
				])) {
					return;
				}
			}

			$client = new ApiClient();

			switch ($step) {
				case BatchQueue::STEP_ANALYZE:
					self::stepAnalyze($client, $row);
					break;
				case BatchQueue::STEP_WAIT_ANALYSIS:
					self::stepWaitAnalysis($client, $row, false);
					break;
				case BatchQueue::STEP_GENERATE:
					self::stepGenerate($client, $row, false);
					break;
				case BatchQueue::STEP_WAIT_GENERATE:
					self::stepWaitGenerate($client, $row, false);
					break;
				case BatchQueue::STEP_GENERATE_PREVIEW:
					self::stepGenerate($client, $row, true);
					break;
				case BatchQueue::STEP_WAIT_GENERATE_PREVIEW:
					self::stepWaitGenerate($client, $row, true);
					break;
				case BatchQueue::STEP_SAVE:
					self::stepSave($row);
					break;
				case BatchQueue::STEP_RECHECK:
					self::stepRecheck($client, $row);
					break;
				case BatchQueue::STEP_WAIT_RECHECK:
					self::stepWaitAnalysis($client, $row, true);
					break;
				default:
					BatchQueue::mark($id, BatchQueue::STATUS_FAILED, [
						'ERROR' => 'Unknown step: ' . $step,
						'expect_status' => BatchQueue::STATUS_RUNNING,
					]);
			}
		} finally {
			BatchQueue::releaseWorkerLock($id);
		}
	}

	/**
	 * Для refine нет первого анализа в этом цикле — фиксируем текущий балл как «до»,
	 * чтобы повторный анализ записался как «после».
	 */
	protected static function seedRefineBeforeScore(array $row, int $historyId): void
	{
		$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		$entityId = (int) ($row['ENTITY_ID'] ?? 0);
		// Не переписываем чужой open/saved цикл (например после analyze_only)
		WorkHistory::abandonOpenCycles($entityType, $entityId);
		$scores = WorkHistory::mapLatestScores([$entityId], $entityType);
		$score = $scores[$entityId] ?? [];
		$entity = $entityType === 'S'
			? CatalogRepository::findSection($entityId)
			: CatalogRepository::findElement($entityId);
		$sent = self::analysisParams($row);
		$wh = WorkHistory::recordScore([
			'engine' => $sent['engine'],
			'region' => $sent['region'],
			'top' => $sent['top'],
			'entity_type' => $entityType,
			'entity_id' => $entityId,
			'name' => (string) ($entity['name'] ?? ''),
			'url' => (string) ($row['URL'] ?? ''),
			'phrase' => (string) ($row['PHRASE'] ?? ''),
			'history_id' => $historyId,
			'points' => $score['points'] ?? null,
			'points_ideal' => $score['points_ideal'] ?? null,
			'role' => 'before',
			'run_mode' => BatchQueue::MODE_REFINE,
			'prompt_detail_id' => (int) ($row['PROMPT_DETAIL_ID'] ?? 0),
			'prompt_preview_id' => (int) ($row['PROMPT_PREVIEW_ID'] ?? 0),
		]);
		if (empty($wh['ok'])) {
			throw new \RuntimeException('не удалось зафиксировать балл «до» для доработки: ' . (string) ($wh['error'] ?? ''));
		}
		$workId = isset($wh['row']['id']) ? (int) $wh['row']['id'] : 0;
		if ($workId <= 0) {
			throw new \RuntimeException('пустой work_history_id после seed refine');
		}
		BatchQueue::mark((int) $row['ID'], BatchQueue::STATUS_RUNNING, [
			'WORK_HISTORY_ID' => $workId,
		]);
		$row['WORK_HISTORY_ID'] = $workId;
	}

	protected static function crawlUrl(array $row): string
	{
		$browse = trim((string) ($row['URL'] ?? ''));
		if ($browse === '' || !Config::isAllowedAnalysisUrl($browse)) {
			throw new \RuntimeException('url must belong to configured site host');
		}
		list($crawlUrl, $crawlErr) = UrlBuilder::forCabinetCrawl($browse);
		if ($crawlErr !== null || $crawlUrl === '') {
			throw new \RuntimeException($crawlErr ?: 'crawl url empty');
		}
		if (!Config::isAllowedAnalysisUrl($crawlUrl)) {
			$host = Config::hostOf($crawlUrl);
			// локальный кабинет может краулить loopback после rewrite
			if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
				throw new \RuntimeException('crawl url failed allowlist');
			}
		}
		return $crawlUrl;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{engine:string,region:string,top:int}
	 */
	protected static function analysisParams(array $row): array
	{
		return Config::analysisParamsFromOpts([
			'engine' => (string) ($row['ANALYSIS_ENGINE'] ?? ''),
			'region' => (string) ($row['ANALYSIS_REGION'] ?? ''),
			'top' => (int) ($row['ANALYSIS_TOP'] ?? 0),
		]);
	}

	protected static function stepAnalyze(ApiClient $client, array $row): void
	{
		$id = (int) $row['ID'];
		$crawlUrl = self::crawlUrl($row);
		$result = $client->startAnalysis($crawlUrl, (string) $row['PHRASE'], self::analysisParams($row));
		$analysisId = (string) ($result['analysis_id'] ?? '');
		if ($analysisId === '') {
			throw new \RuntimeException('Empty analysis_id');
		}
		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
			'STEP' => BatchQueue::STEP_WAIT_ANALYSIS,
			'ANALYSIS_ID' => $analysisId,
			'ERROR' => null,
		]);
	}

	/**
	 * @param bool $isRecheck after-save analysis
	 */
	protected static function stepWaitAnalysis(ApiClient $client, array $row, bool $isRecheck): void
	{
		$id = (int) $row['ID'];
		$analysisId = (string) ($row['ANALYSIS_ID'] ?? '');
		if ($analysisId === '') {
			throw new \RuntimeException('Missing analysis_id');
		}
		$status = self::pollRemote($row, static function () use ($client, $analysisId) {
			return $client->getAnalysis($analysisId);
		});
		if ($status === null) {
			return;
		}
		$st = (string) ($status['status'] ?? '');
		if ($st === 'failed') {
			$err = trim((string) ($status['error'] ?? ''));
			if ($err === '' || $err === 'analysis_failed') {
				$err = 'кабинет вернул failed без текста';
			}
			$which = $isRecheck ? 'повторный анализ после сохранения' : 'ожидание анализа';
			throw new \RuntimeException($which . ': ' . $err);
		}
		if ($st !== 'done') {
			if (self::waitInCabinetQueue($row, $st, $isRecheck ? 'повторный анализ' : 'анализ')) {
				return;
			}
			// UPDATED_AT не трогаем на каждом poll — иначе таймаут никогда не сработает
			$waitSec = BatchQueue::ageSeconds($row['UPDATED_AT'] ?? null);
			if ($waitSec > self::WAIT_MAX_SEC) {
				$which = $isRecheck ? 'повторный анализ' : 'анализ';
				throw new \RuntimeException(
					$which . ' завис в кабинете (status=' . $st . ', ' . $waitSec . ' с). Локально: ./scripts/dev-relevance-queue.sh'
				);
			}
			return;
		}

		$historyId = isset($status['history_id']) ? (int) $status['history_id'] : 0;
		if ($historyId <= 0) {
			throw new \RuntimeException('Empty history_id');
		}

		$entityId = (int) $row['ENTITY_ID'];
		$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		$entity = $entityType === 'S'
			? CatalogRepository::findSection($entityId)
			: CatalogRepository::findElement($entityId);
		$scorePayload = [
			'entity_type' => $entityType,
			'entity_id' => $entityId,
			'name' => (string) ($entity['name'] ?? ''),
			'url' => (string) ($row['URL'] ?? ''),
			'phrase' => (string) ($row['PHRASE'] ?? ''),
			'history_id' => $historyId,
			'points' => $status['points'] ?? null,
			'points_ideal' => $status['points_ideal'] ?? ($status['ideal'] ?? null),
			'coverage' => $status['coverage'] ?? null,
			'density' => $status['density'] ?? null,
			'position' => $status['position'] ?? null,
			'engine' => $status['engine'] ?? null,
			'region' => $status['region'] ?? null,
			'top' => $status['top'] ?? null,
			'role' => $isRecheck ? 'after' : 'before',
			'run_mode' => BatchQueue::normalizeRunMode((string) ($row['RUN_MODE'] ?? BatchQueue::MODE_FULL)),
			'prompt_detail_id' => (int) ($row['PROMPT_DETAIL_ID'] ?? 0),
			'prompt_preview_id' => (int) ($row['PROMPT_PREVIEW_ID'] ?? 0),
		];
		// подтянуть метрики из history если в analysis их нет
		try {
			$hist = $client->getHistory($historyId);
			foreach (['points', 'points_ideal', 'coverage', 'density', 'position', 'engine', 'region', 'top'] as $k) {
				if (($scorePayload[$k] === null || $scorePayload[$k] === '') && isset($hist[$k])) {
					$scorePayload[$k] = $hist[$k];
				}
			}
			if (isset($hist['score'])) {
				$scorePayload['points'] = $scorePayload['points'] ?? $hist['score'];
			}
		} catch (\Throwable $e) {
			// не критично
		}
		// кабинет не вернул параметры — берём те, с которыми запускали анализ
		$sent = self::analysisParams($row);
		foreach (['engine', 'region', 'top'] as $k) {
			if ($scorePayload[$k] === null || $scorePayload[$k] === '') {
				$scorePayload[$k] = $sent[$k];
			}
		}

		$wh = WorkHistory::recordScore($scorePayload);
		$workId = isset($wh['row']['id']) ? (int) $wh['row']['id'] : (int) ($row['WORK_HISTORY_ID'] ?? 0);

		if ($isRecheck) {
			if ($entityType === 'S') {
				CatalogRepository::markSectionAutoAt($entityId);
			} else {
				CatalogRepository::markElementAutoAt($entityId);
			}
			BatchQueue::mark($id, BatchQueue::STATUS_DONE, [
				'STEP' => BatchQueue::STEP_DONE,
				'HISTORY_ID' => $historyId,
				'WORK_HISTORY_ID' => $workId > 0 ? $workId : null,
				'ERROR' => null,
			]);
			return;
		}

		$runMode = strtolower((string) ($row['RUN_MODE'] ?? BatchQueue::MODE_FULL));
		if ($runMode === BatchQueue::MODE_ANALYZE_ONLY) {
			if ($workId > 0) {
				WorkHistory::closeAnalyzeOnlyCycle($workId);
			}
			BatchQueue::mark($id, BatchQueue::STATUS_DONE, [
				'STEP' => BatchQueue::STEP_DONE,
				'HISTORY_ID' => $historyId,
				'WORK_HISTORY_ID' => $workId > 0 ? $workId : null,
				'ERROR' => null,
			]);
			return;
		}

		$policy = (string) ($row['EXISTING_POLICY'] ?? BatchQueue::POLICY_OVERWRITE);
		$hasDetail = $entityType === 'S'
			? !CatalogRepository::isSectionDescriptionEmpty($entityId)
			: !CatalogRepository::isElementDetailEmpty($entityId);
		if ($hasDetail && $policy === BatchQueue::POLICY_SKIP) {
			if ($entityType === 'S') {
				CatalogRepository::markSectionAutoAt($entityId);
			} else {
				CatalogRepository::markElementAutoAt($entityId);
			}
			BatchQueue::mark($id, BatchQueue::STATUS_SKIPPED, [
				'STEP' => BatchQueue::STEP_DONE,
				'HISTORY_ID' => $historyId,
				'WORK_HISTORY_ID' => $workId > 0 ? $workId : null,
				'ERROR' => null,
			]);
			return;
		}

		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
			'STEP' => BatchQueue::STEP_GENERATE,
			'HISTORY_ID' => $historyId,
			'WORK_HISTORY_ID' => $workId > 0 ? $workId : null,
			'ERROR' => null,
		]);
	}

	protected static function buildKeywordsFromTlp(ApiClient $client, int $historyId, int $missLim, int $diffLim): array
	{
		$tlp = $client->getTlp($historyId);
		$missing = is_array($tlp['missing'] ?? null) ? $tlp['missing'] : [];
		$diff = is_array($tlp['diff'] ?? null) ? $tlp['diff'] : [];
		$keywords = [];
		foreach (array_slice($missing, 0, max(0, $missLim)) as $item) {
			$word = trim((string) ($item['word'] ?? ''));
			if ($word === '') {
				continue;
			}
			$keywords[] = [
				'word' => $word,
				'count' => max(1, (int) ($item['suggested_count'] ?? 1)),
			];
		}
		foreach (array_slice($diff, 0, max(0, $diffLim)) as $item) {
			$word = trim((string) ($item['word'] ?? ''));
			if ($word === '') {
				continue;
			}
			$keywords[] = [
				'word' => $word,
				'count' => max(1, (int) ($item['suggested_count'] ?? 1)),
			];
		}
		// кабинет режет до 80
		if (count($keywords) > 80) {
			$keywords = array_slice($keywords, 0, 80);
		}
		return $keywords;
	}

	protected static function stepGenerate(ApiClient $client, array $row, bool $preview): void
	{
		$id = (int) $row['ID'];
		$historyId = (int) ($row['HISTORY_ID'] ?? 0);
		if ($historyId <= 0) {
			throw new \RuntimeException('history_id required for generate');
		}
		$keywords = self::buildKeywordsFromTlp(
			$client,
			$historyId,
			(int) ($row['TLP_MISSING_LIMIT'] ?? 300),
			(int) ($row['TLP_DIFF_LIMIT'] ?? 5)
		);
		$type = $preview
			? Prompts::TYPE_PREVIEW
			: (strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S'
				? Prompts::TYPE_CATEGORY
				: Prompts::TYPE_DETAIL);
		$promptId = $preview
			? (int) ($row['PROMPT_PREVIEW_ID'] ?? 0)
			: (int) ($row['PROMPT_DETAIL_ID'] ?? 0);
		$runMode = BatchQueue::normalizeRunMode((string) ($row['RUN_MODE'] ?? BatchQueue::MODE_FULL));
		if ($promptId <= 0 && $runMode !== BatchQueue::MODE_ANALYZE_ONLY) {
			try {
				$promptId = Prompts::resolveEnqueuePromptId($type, 0, $runMode);
			} catch (\InvalidArgumentException $e) {
				throw new \RuntimeException($e->getMessage(), 0, $e);
			}
		}
		$extra = [
			'history_id' => $historyId,
			'run_mode' => $runMode,
		];
		if ($promptId > 0) {
			$extra['prompt_id'] = $promptId;
		}
		$res = $client->startGenerate($type, self::crawlUrl($row), $keywords, $extra);
		$recordId = (int) ($res['record_id'] ?? 0);
		if ($recordId <= 0) {
			throw new \RuntimeException('Empty generate record_id');
		}
		$fields = [
			'STEP' => $preview ? BatchQueue::STEP_WAIT_GENERATE_PREVIEW : BatchQueue::STEP_WAIT_GENERATE,
			'GEN_STARTED_AT' => BatchQueue::now(),
			'ERROR' => null,
		];
		if ($preview) {
			$fields['GEN_PREVIEW_RECORD_ID'] = $recordId;
		} else {
			$fields['GEN_RECORD_ID'] = $recordId;
		}
		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, $fields);
	}

	protected static function stepWaitGenerate(ApiClient $client, array $row, bool $preview): void
	{
		$id = (int) $row['ID'];
		$recordId = $preview
			? (int) ($row['GEN_PREVIEW_RECORD_ID'] ?? 0)
			: (int) ($row['GEN_RECORD_ID'] ?? 0);
		if ($recordId <= 0) {
			throw new \RuntimeException('Missing gen record_id');
		}
		$res = self::pollRemote($row, static function () use ($client, $recordId) {
			return $client->getGenerate($recordId);
		});
		if ($res === null) {
			return;
		}
		$st = (string) ($res['status'] ?? '');
		if ($st === 'failed') {
			$err = (string) ($res['error'] ?? 'generate_failed');
			$attempt = (int) ($row['GEN_ATTEMPTS'] ?? 0);
			if ($attempt < 2 && self::isTransientRemoteError($err)) {
				BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
					'STEP' => $preview ? BatchQueue::STEP_GENERATE_PREVIEW : BatchQueue::STEP_GENERATE,
					'GEN_ATTEMPTS' => $attempt + 1,
					'ERROR' => null,
				]);
				return;
			}
			throw new \RuntimeException($err);
		}
		if ($st !== 'completed' && $st !== 'done') {
			if (self::isRemoteWaitingStatus($st) && self::resubmitStuckGenerate($row, $preview, $st)) {
				return;
			}
			if (self::waitInCabinetQueue($row, $st, $preview ? 'генерация анонса' : 'генерация описания')) {
				return;
			}
			// Не bump UPDATED_AT на poll — иначе ceiling не сработает
			$waitSec = BatchQueue::ageSeconds($row['UPDATED_AT'] ?? null);
			if ($waitSec > self::WAIT_MAX_SEC) {
				throw new \RuntimeException(
					'Генерация зависла (status=' . $st . ', ' . $waitSec . ' с)'
				);
			}
			return;
		}
		$text = (string) ($res['result'] ?? '');
		if (trim($text) === '') {
			throw new \RuntimeException('Empty generate result');
		}

		$next = [
			'ERROR' => null,
		];
		if ($preview) {
			$next['PREVIEW_TEXT'] = $text;
			$next['STEP'] = BatchQueue::STEP_SAVE;
		} else {
			$vmd = CatalogRepository::extractValidVmdArticle($text);
			if (!$vmd['ok']) {
				throw new \RuntimeException($vmd['error']);
			}
			$next['DETAIL_TEXT'] = $vmd['html'];
			$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
			$wantPreview = $entityType !== 'S' && (($row['GEN_PREVIEW'] ?? 'N') === 'Y');
			$next['STEP'] = $wantPreview
				? BatchQueue::STEP_GENERATE_PREVIEW
				: BatchQueue::STEP_SAVE;
		}
		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, $next);
	}

	/**
	 * Опрос статуса в кабинете: временный сбой (5xx, 429, таймаут) не валит задание —
	 * пишем пометку и ждём следующего тика, пока не выйдет WAIT_MAX_SEC с начала шага.
	 */
	protected static function pollRemote(array $row, callable $fn): ?array
	{
		$id = (int) $row['ID'];
		try {
			$res = $fn();
		} catch (\Throwable $e) {
			$code = (int) $e->getCode();
			$transient = in_array($code, [0, 429, 500, 502, 503, 504], true) || self::isTransientRemoteError($e->getMessage());
			if (!$transient || BatchQueue::ageSeconds($row['UPDATED_AT'] ?? null) > self::WAIT_MAX_SEC) {
				throw $e;
			}
			BatchQueue::note($id, 'кабинет временно не ответил (' . $e->getMessage() . '), повторю');
			return null;
		}
		if (trim((string) ($row['ERROR'] ?? '')) !== '') {
			BatchQueue::note($id, null);
		}
		return $res;
	}

	/**
	 * Генерация, которую кабинет так и не взял в работу (pending дольше GEN_PENDING_MAX_SEC),
	 * отправляется заново — иначе она держит слот CONCURRENCY до WAIT_QUEUED_MAX_SEC.
	 * true — строка обработана (перезапущена или помечена failed).
	 */
	protected static function resubmitStuckGenerate(array $row, bool $preview, string $st): bool
	{
		$id = (int) $row['ID'];
		$startedAt = trim((string) ($row['GEN_STARTED_AT'] ?? ''));
		if ($startedAt === '') {
			BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, ['GEN_STARTED_AT' => BatchQueue::now()]);
			return false;
		}
		if (BatchQueue::ageSeconds($startedAt) <= self::GEN_PENDING_MAX_SEC) {
			return false;
		}
		$attempt = (int) ($row['GEN_ATTEMPTS'] ?? 0);
		$hours = (int) round(self::GEN_PENDING_MAX_SEC / 3600);
		if ($attempt >= self::GEN_RESUBMIT_MAX) {
			throw new \RuntimeException(
				($preview ? 'генерация анонса' : 'генерация описания')
				. ': кабинет не взял задание за ' . $hours . ' ч, попыток ' . ($attempt + 1) . ' (status=' . $st . ')'
			);
		}
		$fields = [
			'STEP' => $preview ? BatchQueue::STEP_GENERATE_PREVIEW : BatchQueue::STEP_GENERATE,
			'GEN_ATTEMPTS' => $attempt + 1,
			'GEN_STARTED_AT' => null,
			'ERROR' => 'кабинет не взял генерацию за ' . $hours . ' ч — отправляю заново',
		];
		$fields[$preview ? 'GEN_PREVIEW_RECORD_ID' : 'GEN_RECORD_ID'] = null;
		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, $fields);

		return true;
	}

	public static function isRemoteWaitingStatus(string $st): bool
	{
		return in_array(strtolower(trim($st)), self::REMOTE_WAITING_STATUSES, true);
	}

	/**
	 * Задание ещё стоит в очереди кабинета: сдвигаем UPDATED_AT (час на выполнение считается
	 * с момента, когда кабинет возьмёт его в работу) и пишем пометку. false — статус не «ожидание».
	 */
	protected static function waitInCabinetQueue(array $row, string $st, string $what): bool
	{
		if (!self::isRemoteWaitingStatus($st)) {
			return false;
		}
		$totalSec = BatchQueue::ageSeconds($row['CREATED_AT'] ?? null);
		if ($totalSec > self::WAIT_QUEUED_MAX_SEC) {
			throw new \RuntimeException(
				$what . ': кабинет так и не взял задание в работу за ' . round($totalSec / 3600) . ' ч (status=' . $st . ')'
			);
		}
		BatchQueue::touchWaiting(
			(int) $row['ID'],
			'ждёт в очереди кабинета Titlo (' . $what . ')'
		);

		return true;
	}

	protected static function isTransientRemoteError(string $err): bool
	{
		$err = mb_strtolower($err);
		foreach (['timed out', 'timeout', 'таймаут', 'не ответил', 'curl error 28', 'curl error 52', 'curl error 56', 'http 500', '502', '503', '504', '429'] as $needle) {
			if (mb_strpos($err, $needle) !== false) {
				return true;
			}
		}

		return false;
	}

	protected static function stepSave(array $row): void
	{
		$id = (int) $row['ID'];
		$entityId = (int) $row['ENTITY_ID'];
		$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		$detail = array_key_exists('DETAIL_TEXT', $row) ? (string) $row['DETAIL_TEXT'] : null;
		$preview = null;
		if ($entityType !== 'S' && ($row['GEN_PREVIEW'] ?? 'N') === 'Y' && array_key_exists('PREVIEW_TEXT', $row)) {
			$preview = (string) $row['PREVIEW_TEXT'];
		}
		if ($detail === null || trim($detail) === '') {
			throw new \RuntimeException('Nothing to save');
		}
		$vmd = CatalogRepository::extractValidVmdArticle($detail);
		if (!$vmd['ok']) {
			throw new \RuntimeException($vmd['error']);
		}
		$detail = $vmd['html'];
		if ($entityType === 'S') {
			if (!CatalogRepository::saveSectionDescription($entityId, $detail)) {
				throw new \RuntimeException('saveSectionDescription failed');
			}
			$entity = CatalogRepository::findSection($entityId);
		} else {
			if (!CatalogRepository::saveElementTexts($entityId, $preview, $detail)) {
				throw new \RuntimeException('saveElementTexts failed');
			}
			$entity = CatalogRepository::findElement($entityId);
		}

		$work = WorkHistory::markSaved([
			'entity_type' => $entityType,
			'entity_id' => $entityId,
			'name' => (string) ($entity['name'] ?? ''),
			'url' => (string) ($row['URL'] ?? ''),
			'phrase' => (string) ($row['PHRASE'] ?? ''),
			'preview_chars' => $entityType === 'S'
				? CatalogRepository::plainTextLength($detail)
				: ($preview !== null ? CatalogRepository::plainTextLength($preview) : 0),
			'detail_chars' => $entityType === 'S' ? 0 : CatalogRepository::plainTextLength($detail),
			'run_mode' => BatchQueue::normalizeRunMode((string) ($row['RUN_MODE'] ?? BatchQueue::MODE_FULL)),
			'prompt_detail_id' => (int) ($row['PROMPT_DETAIL_ID'] ?? 0),
			'prompt_preview_id' => (int) ($row['PROMPT_PREVIEW_ID'] ?? 0),
		]);
		$workId = isset($work['row']['id']) ? (int) $work['row']['id'] : (int) ($row['WORK_HISTORY_ID'] ?? 0);

		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
			'STEP' => BatchQueue::STEP_RECHECK,
			'WORK_HISTORY_ID' => $workId > 0 ? $workId : null,
			'ERROR' => null,
		]);
	}

	protected static function stepRecheck(ApiClient $client, array $row): void
	{
		$id = (int) $row['ID'];
		$entityType = strtoupper((string) ($row['ENTITY_TYPE'] ?? 'E')) === 'S' ? 'S' : 'E';
		CatalogRepository::flushPublicPageCache(
			(int) ($row['ENTITY_ID'] ?? 0),
			$entityType,
			(string) ($row['URL'] ?? '')
		);
		$result = $client->startAnalysis(self::crawlUrl($row), (string) $row['PHRASE'], self::analysisParams($row));
		$analysisId = (string) ($result['analysis_id'] ?? '');
		if ($analysisId === '') {
			throw new \RuntimeException('Empty recheck analysis_id');
		}
		BatchQueue::mark($id, BatchQueue::STATUS_RUNNING, [
			'STEP' => BatchQueue::STEP_WAIT_RECHECK,
			'ANALYSIS_ID' => $analysisId,
			'ERROR' => null,
		]);
	}
}
