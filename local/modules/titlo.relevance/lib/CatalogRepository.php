<?php

namespace Titlo\Relevance;

class CatalogRepository
{
	/**
	 * Поиск в списках: ID / название / код / короткая фраза / полный URL.
	 * Несколько слов — все токены обязательны (AND), порядок и регистр не важны,
	 * достаточно вхождения части слова (LIKE %token%).
	 * Пустая строка — без доп. условия.
	 */
	public static function sqlPhraseSearchCondition(
		string $q,
		string $tableAlias,
		string $entityType,
		string $phraseCol
	): string {
		$q = trim($q);
		if ($q === '') {
			return '';
		}
		$alias = preg_replace('#[^A-Za-z0-9_]#', '', $tableAlias) ?: 'BE';
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$phraseCol = preg_replace('#[^A-Za-z0-9_]#', '', $phraseCol) ?: 'UF_TITLO_PHRASE';

		$urlIds = UrlBuilder::resolveCatalogIdsFromUrl($q, $entityType);
		if ($urlIds !== null) {
			if ($urlIds === []) {
				return '1 = 0';
			}
			$ids = array_values(array_unique(array_filter(array_map('intval', $urlIds))));
			if ($ids === []) {
				return '1 = 0';
			}
			return $alias . '.ID IN (' . implode(',', $ids) . ')';
		}

		if (ctype_digit($q)) {
			return $alias . '.ID = ' . (int) $q;
		}

		$tokens = self::searchTokens($q);
		if ($tokens === []) {
			return '1 = 0';
		}

		$parts = [];
		foreach ($tokens as $token) {
			$like = Config::forLike($token);
			$parts[] = '(' . $alias . '.NAME LIKE "%' . $like . '%" OR '
				. $alias . '.CODE LIKE "%' . $like . '%" OR UTS.' . $phraseCol . ' LIKE "%' . $like . '%")';
		}
		return '(' . implode(' AND ', $parts) . ')';
	}

	/**
	 * SQL-выражение релевантности для ORDER BY (больше = лучше).
	 */
	public static function sqlSearchRelevanceScore(string $tableAlias, string $q, ?string $phraseCol = null): string
	{
		global $DB;
		$alias = preg_replace('#[^A-Za-z0-9_]#', '', $tableAlias) ?: 'BE';
		$q = trim($q);
		if ($q === '' || ctype_digit($q)) {
			return '0';
		}
		$tokens = self::searchTokens($q);
		if ($tokens === []) {
			return '0';
		}

		$fullLike = Config::forLike($q);
		$parts = [
			'(CASE WHEN LOWER(' . $alias . '.NAME) = LOWER("' . $DB->ForSql($q) . '") THEN 1000 ELSE 0 END)',
			'(CASE WHEN ' . $alias . '.NAME LIKE "' . $fullLike . '%" THEN 400 ELSE 0 END)',
			'(CASE WHEN ' . $alias . '.NAME LIKE "%' . $fullLike . '%" THEN 200 ELSE 0 END)',
			'(CASE WHEN ' . $alias . '.CODE LIKE "%' . $fullLike . '%" THEN 100 ELSE 0 END)',
		];
		$safePhrase = $phraseCol !== null && $phraseCol !== ''
			? preg_replace('#[^A-Za-z0-9_]#', '', $phraseCol)
			: '';
		if ($safePhrase !== '') {
			$parts[] = '(CASE WHEN UTS.' . $safePhrase . ' LIKE "%' . $fullLike . '%" THEN 80 ELSE 0 END)';
		}
		foreach ($tokens as $i => $token) {
			$like = Config::forLike($token);
			$w = max(10, 80 - ($i * 10));
			$parts[] = '(CASE WHEN ' . $alias . '.NAME LIKE "%' . $like . '%" THEN ' . $w . ' ELSE 0 END)';
			if ($safePhrase !== '') {
				$parts[] = '(CASE WHEN UTS.' . $safePhrase . ' LIKE "%' . $like . '%" THEN ' . (int) max(5, $w / 2) . ' ELSE 0 END)';
			}
		}
		return '(' . implode(' + ', $parts) . ')';
	}

	/**
	 * Варианты полей для настроек модуля.
	 *
	 * @return array<int, array{value:string,label:string}>
	 */
	public static function catalogTextFieldOptions(string $entityType): array
	{
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$iblockId = Config::iblockId();
		$out = [];
		if ($entityType === 'E') {
			$out[] = ['value' => 'PREVIEW_TEXT', 'label' => 'Анонс (PREVIEW_TEXT)'];
			$out[] = ['value' => 'DETAIL_TEXT', 'label' => 'Подробно (DETAIL_TEXT)'];
		} else {
			$out[] = ['value' => 'DESCRIPTION', 'label' => 'Описание раздела (DESCRIPTION)'];
		}
		if ($iblockId <= 0) {
			return $out;
		}

		$seen = [];
		foreach ($out as $opt) {
			$seen[$opt['value']] = true;
		}

		$entityId = 'IBLOCK_' . $iblockId . ($entityType === 'S' ? '_SECTION' : '_ELEMENT');
		if (class_exists('CUserTypeEntity')) {
			$uf = \CUserTypeEntity::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['ENTITY_ID' => $entityId]);
			while ($row = $uf->Fetch()) {
				$code = strtoupper(trim((string) ($row['FIELD_NAME'] ?? '')));
				if (!preg_match('/^UF_[A-Z0-9_]+$/', $code) || isset($seen[$code])) {
					continue;
				}
				$label = '';
				foreach (['EDIT_FORM_LABEL', 'LIST_COLUMN_LABEL', 'LIST_FILTER_LABEL'] as $lk) {
					$raw = $row[$lk] ?? '';
					if (is_array($raw)) {
						$lang = defined('LANGUAGE_ID') ? (string) LANGUAGE_ID : 'ru';
						$label = trim((string) ($raw[$lang] ?? reset($raw) ?: ''));
					} else {
						$label = trim((string) $raw);
					}
					if ($label !== '' && strcasecmp($label, 'Array') !== 0) {
						break;
					}
					$label = '';
				}
				$seen[$code] = true;
				$out[] = [
					'value' => $code,
					'label' => ($label !== '' ? $label : $code) . ' (' . $code . ')',
				];
			}
		}

		if ($entityType === 'E' && class_exists('CIBlockProperty')) {
			$props = \CIBlockProperty::GetList(
				['SORT' => 'ASC', 'ID' => 'ASC'],
				['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y']
			);
			while ($row = $props->Fetch()) {
				$type = (string) ($row['PROPERTY_TYPE'] ?? '');
				$userType = (string) ($row['USER_TYPE'] ?? '');
				// Текст / число / HTML — без файлов, привязок, списков
				if (in_array($type, ['F', 'G', 'E', 'L'], true)) {
					continue;
				}
				if ($type === 'N' && $userType === '') {
					// числа обычно не для SEO-текстов
					continue;
				}
				if ($userType !== '' && !in_array($userType, ['HTML', 'SASDString', 'Date', 'DateTime'], true) && $type !== 'S') {
					continue;
				}
				$code = strtoupper(trim((string) ($row['CODE'] ?? '')));
				$propId = (int) ($row['ID'] ?? 0);
				if ($code !== '' && preg_match('/^[A-Z0-9_]+$/', $code)) {
					$value = 'PROP:' . $code;
				} elseif ($propId > 0) {
					$value = 'PROP_ID:' . $propId;
				} else {
					continue;
				}
				if (isset($seen[$value])) {
					continue;
				}
				$seen[$value] = true;
				$name = trim((string) ($row['NAME'] ?? $code));
				$suffix = $code !== '' ? $code : ('ID ' . $propId);
				$out[] = [
					'value' => $value,
					'label' => ($name !== '' ? $name : $suffix) . ' (свойство ' . $suffix . ')',
				];
			}
		}

		return $out;
	}

	/**
	 * SQL-выражение текста (для фильтра «пусто / заполнено» и длины).
	 */
	public static function sqlCatalogTextExpr(string $field, string $rowAlias): string
	{
		$alias = preg_replace('#[^A-Za-z0-9_]#', '', $rowAlias) ?: 'BE';
		$field = Config::normalizeCatalogTextField($field, 'DETAIL_TEXT');
		if (in_array($field, ['PREVIEW_TEXT', 'DETAIL_TEXT', 'DESCRIPTION'], true)) {
			return $alias . '.' . $field;
		}
		if (preg_match('/^UF_[A-Z0-9_]+$/', $field)) {
			return 'UTS.' . $field;
		}
		if (preg_match('/^PROP:([A-Z0-9_]+)$/', $field, $m)) {
			$iblockId = (int) Config::iblockId();
			$code = $m[1];
			return '(SELECT P.VALUE FROM b_iblock_element_property P'
				. ' INNER JOIN b_iblock_property IP ON IP.ID = P.IBLOCK_PROPERTY_ID'
				. ' WHERE P.IBLOCK_ELEMENT_ID = ' . $alias . '.ID'
				. ' AND IP.IBLOCK_ID = ' . $iblockId
				. " AND IP.CODE = '" . $code . "'"
				. ' LIMIT 1)';
		}
		if (preg_match('/^PROP_ID:(\d+)$/', $field, $m)) {
			$propId = (int) $m[1];
			return '(SELECT P.VALUE FROM b_iblock_element_property P'
				. ' WHERE P.IBLOCK_ELEMENT_ID = ' . $alias . '.ID'
				. ' AND P.IBLOCK_PROPERTY_ID = ' . $propId
				. ' LIMIT 1)';
		}

		return $alias . '.DETAIL_TEXT';
	}

	protected static function plainCatalogText(string $raw): string
	{
		return trim(html_entity_decode(strip_tags($raw), ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * Длина текста в символах БЕЗ HTML-разметки (счётчики «до/после» в истории и сохранениях).
	 */
	public static function plainTextLength(string $raw): int
	{
		return mb_strlen(self::plainCatalogText($raw));
	}

	/**
	 * Извлекает и валидирует единственный блок <article class="vmd-desc">…</article> из ответа нейросети.
	 * Всё, что за пределами этого блока (markdown-обёртки, пояснения и т.п.), отбрасывается.
	 * Если блоков 0, больше 1, тег не закрыт или внутри нет видимого текста — возвращает ok=false.
	 *
	 * @return array{ok:bool,html:string,error:string}
	 */
	public static function extractValidVmdArticle(string $raw): array
	{
		$openRe = '/<article\b[^>]*\bclass\s*=\s*(?:"[^"]*\bvmd-desc\b[^"]*"|\'[^\']*\bvmd-desc\b[^\']*\')[^>]*>/i';
		$count = preg_match_all($openRe, $raw, $openMatches, PREG_OFFSET_CAPTURE);
		if ($count === false || $count === 0) {
			return [
				'ok' => false,
				'html' => '',
				'error' => 'Невалидный ответ нейросети: отсутствует <article class="vmd-desc">',
			];
		}
		if ($count > 1) {
			return [
				'ok' => false,
				'html' => '',
				'error' => 'Невалидный ответ нейросети: найдено несколько <article class="vmd-desc"> (' . $count . ')',
			];
		}

		$startPos = (int) $openMatches[0][0][1];
		$openTagLen = strlen((string) $openMatches[0][0][0]);
		$cursor = $startPos + $openTagLen;
		$depth = 1;
		$endPos = null;

		while (preg_match('/<(\/?)article\b[^>]*>/i', $raw, $m, PREG_OFFSET_CAPTURE, $cursor)) {
			$isClose = ($m[1][0] === '/');
			$tagPos = (int) $m[0][1];
			$tagLen = strlen((string) $m[0][0]);
			$cursor = $tagPos + $tagLen;
			$depth += $isClose ? -1 : 1;
			if ($depth === 0) {
				$endPos = $cursor;
				break;
			}
		}

		if ($endPos === null) {
			return [
				'ok' => false,
				'html' => '',
				'error' => 'Невалидный ответ нейросети: незакрытый тег <article class="vmd-desc">',
			];
		}

		$html = substr($raw, $startPos, $endPos - $startPos);
		if (self::plainTextLength($html) === 0) {
			return [
				'ok' => false,
				'html' => '',
				'error' => 'Невалидный ответ нейросети: пустой блок <article class="vmd-desc">',
			];
		}

		return [
			'ok' => true,
			'html' => $html,
			'error' => '',
		];
	}

	protected static function catalogTextLooksLikeHtml(string $value): bool
	{
		return (bool) preg_match('/<\s*\/?\s*[a-z][a-z0-9]*\b[^>]*>/i', $value);
	}

	protected static function readCatalogFieldValue(string $entityType, int $id, string $field, array $standard = []): string
	{
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$field = Config::normalizeCatalogTextField(
			$field,
			$entityType === 'S' ? 'DESCRIPTION' : 'DETAIL_TEXT'
		);
		if (in_array($field, ['PREVIEW_TEXT', 'DETAIL_TEXT', 'DESCRIPTION'], true)) {
			$key = '~' . $field;
			if (array_key_exists($key, $standard)) {
				return (string) $standard[$key];
			}
			if (array_key_exists($field, $standard)) {
				return (string) $standard[$field];
			}
		}
		if (preg_match('/^UF_[A-Z0-9_]+$/', $field)) {
			global $DB;
			$iblockId = (int) Config::iblockId();
			$uts = 'b_uts_iblock_' . $iblockId . ($entityType === 'S' ? '_section' : '_element');
			$row = $DB->Query(
				'SELECT ' . $field . ' AS V FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id
			)->Fetch();

			return (string) ($row['V'] ?? '');
		}
		if ($entityType === 'E' && preg_match('/^PROP:([A-Z0-9_]+)$/', $field, $m)) {
			$prop = \CIBlockElement::GetProperty(
				Config::iblockId(),
				$id,
				[],
				['CODE' => $m[1], 'EMPTY' => 'N']
			)->Fetch();
			if (!$prop) {
				return '';
			}
			$value = $prop['~VALUE'] ?? $prop['VALUE'] ?? '';
			if (is_array($value)) {
				return (string) ($value['TEXT'] ?? '');
			}

			return (string) $value;
		}
		if ($entityType === 'E' && preg_match('/^PROP_ID:(\d+)$/', $field, $m)) {
			$prop = \CIBlockElement::GetProperty(
				Config::iblockId(),
				$id,
				[],
				['ID' => (int) $m[1], 'EMPTY' => 'N']
			)->Fetch();
			if (!$prop) {
				return '';
			}
			$value = $prop['~VALUE'] ?? $prop['VALUE'] ?? '';
			if (is_array($value)) {
				return (string) ($value['TEXT'] ?? '');
			}

			return (string) $value;
		}

		return '';
	}

	protected static function writeCatalogFieldValue(string $entityType, int $id, string $field, string $value, bool $html): bool
	{
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$field = Config::normalizeCatalogTextField(
			$field,
			$entityType === 'S' ? 'DESCRIPTION' : 'DETAIL_TEXT'
		);
		if ($html) {
			$value = self::sanitizeCatalogHtml($value);
		}
		if ($entityType === 'S' && $field === 'DESCRIPTION') {
			$bs = new \CIBlockSection();

			return (bool) $bs->Update($id, [
				'DESCRIPTION' => $value,
				'DESCRIPTION_TYPE' => 'html',
			]);
		}
		if ($entityType === 'E' && ($field === 'PREVIEW_TEXT' || $field === 'DETAIL_TEXT')) {
			$el = new \CIBlockElement();

			return (bool) $el->Update($id, [
				$field => $value,
				$field . '_TYPE' => $html ? 'html' : 'text',
			]);
		}
		if (preg_match('/^UF_[A-Z0-9_]+$/', $field)) {
			return $entityType === 'S'
				? self::updateSectionUserFields($id, [$field => $value])
				: self::updateElementUserFields($id, [$field => $value]);
		}
		if ($entityType === 'E' && preg_match('/^PROP:([A-Z0-9_]+)$/', $field, $m)) {
			$meta = \CIBlockProperty::GetList([], [
				'IBLOCK_ID' => Config::iblockId(),
				'CODE' => $m[1],
			])->Fetch();
			$userType = (string) ($meta['USER_TYPE'] ?? '');
			$stored = $userType === 'HTML'
				? ['VALUE' => ['TEXT' => $value, 'TYPE' => 'HTML']]
				: $value;
			\CIBlockElement::SetPropertyValuesEx($id, Config::iblockId(), [$m[1] => $stored]);

			return true;
		}
		if ($entityType === 'E' && preg_match('/^PROP_ID:(\d+)$/', $field, $m)) {
			$propId = (int) $m[1];
			$meta = \CIBlockProperty::GetByID($propId, Config::iblockId())->Fetch();
			$userType = (string) ($meta['USER_TYPE'] ?? '');
			$stored = $userType === 'HTML'
				? ['VALUE' => ['TEXT' => $value, 'TYPE' => 'HTML']]
				: $value;
			\CIBlockElement::SetPropertyValuesEx($id, Config::iblockId(), [$propId => $stored]);

			return true;
		}

		return false;
	}

	/**
	 * @return array|null
	 */
	public static function findElement(int $id)
	{
		$iblockId = Config::iblockId();
		$res = \CIBlockElement::GetList(
			[],
			['IBLOCK_ID' => $iblockId, 'ID' => $id],
			false,
			false,
			['ID', 'NAME', 'CODE', 'PREVIEW_TEXT', 'DETAIL_TEXT', 'DETAIL_PAGE_URL', 'IBLOCK_ID']
		);
		if ($ob = $res->GetNextElement()) {
			$fields = $ob->GetFields();
			// UF через GetList/GetFields часто пустой — читаем b_uts напрямую (как на «Проверке названий»).
			$phrase = self::getElementPhrase((int) $fields['ID']);

			$eid = (int) $fields['ID'];
			$entity = [
				'type' => 'E',
				'id' => $eid,
				'name' => (string) $fields['NAME'],
				'code' => (string) $fields['CODE'],
				'preview_text' => self::readCatalogFieldValue('E', $eid, Config::previewTextField(), $fields),
				'detail_text' => self::readCatalogFieldValue('E', $eid, Config::detailTextField(), $fields),
				'titlo_phrase' => $phrase,
				'url' => UrlBuilder::fromDetailPageUrl(
					(string) ($fields['DETAIL_PAGE_URL'] ?? ''),
					(string) $fields['CODE'],
					'E'
				),
			];
			$entity['preferred_phrase'] = self::preferredPhrase($entity);

			return $entity;
		}
		return null;
	}

	/**
	 * @return array|null
	 */
	public static function findSection(int $id)
	{
		$iblockId = Config::iblockId();
		$res = \CIBlockSection::GetList(
			[],
			['IBLOCK_ID' => $iblockId, 'ID' => $id],
			false,
			['ID', 'NAME', 'CODE', 'DESCRIPTION', 'SECTION_PAGE_URL', 'IBLOCK_ID']
		);
		if ($fields = $res->GetNext()) {
			$sid = (int) $fields['ID'];
			$phrase = self::getSectionPhrase($sid);
			$entity = [
				'type' => 'S',
				'id' => $sid,
				'name' => (string) $fields['NAME'],
				'code' => (string) $fields['CODE'],
				'description' => self::readCatalogFieldValue('S', $sid, Config::sectionTextField(), $fields),
				'titlo_phrase' => $phrase,
				'url' => UrlBuilder::fromDetailPageUrl(
					(string) ($fields['SECTION_PAGE_URL'] ?? ''),
					(string) $fields['CODE'],
					'S',
					(int) $fields['ID']
				),
			];
			$entity['preferred_phrase'] = self::preferredPhrase($entity);

			return $entity;
		}
		return null;
	}

	/**
	 * Search by ID / NAME / CODE / URL.
	 * Multi-word: все токены должны встретиться в NAME или CODE (AND).
	 * Сортировка по релевантности, не по алфавиту.
	 *
	 * @return array<int, array{id:int,name:string,code:string,type:string}>
	 */
	public static function search(string $entityType, string $q, int $limit = 20): array
	{
		global $DB;

		$iblockId = Config::iblockId();
		$q = trim($q);
		$limit = max(1, min(50, $limit));
		$out = [];
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';

		$urlIds = UrlBuilder::resolveCatalogIdsFromUrl($q, $entityType);
		if ($urlIds !== null) {
			foreach ($urlIds as $id) {
				$id = (int) $id;
				if ($id <= 0) {
					continue;
				}
				if ($entityType === 'S') {
					$row = \CIBlockSection::GetList(
						[],
						['IBLOCK_ID' => $iblockId, 'ID' => $id, 'CHECK_PERMISSIONS' => 'N'],
						false,
						['ID', 'NAME', 'CODE'],
						['nTopCount' => 1]
					)->Fetch();
				} else {
					$row = \CIBlockElement::GetList(
						[],
						['IBLOCK_ID' => $iblockId, 'ID' => $id, 'CHECK_PERMISSIONS' => 'N', 'SHOW_NEW' => 'Y'],
						false,
						['nTopCount' => 1],
						['ID', 'NAME', 'CODE']
					)->Fetch();
				}
				if ($row) {
					$out[] = [
						'id' => (int) $row['ID'],
						'name' => (string) $row['NAME'],
						'code' => (string) $row['CODE'],
						'type' => $entityType,
					];
				}
			}
			return $out;
		}

		if ($q === '') {
			return [];
		}

		if (ctype_digit($q)) {
			$id = (int) $q;
			if ($entityType === 'S') {
				$row = \CIBlockSection::GetList(
					[],
					['IBLOCK_ID' => $iblockId, 'ID' => $id, 'CHECK_PERMISSIONS' => 'N'],
					false,
					['ID', 'NAME', 'CODE'],
					['nTopCount' => 1]
				)->Fetch();
			} else {
				$row = \CIBlockElement::GetList(
					[],
					['IBLOCK_ID' => $iblockId, 'ID' => $id, 'CHECK_PERMISSIONS' => 'N', 'SHOW_NEW' => 'Y'],
					false,
					['nTopCount' => 1],
					['ID', 'NAME', 'CODE']
				)->Fetch();
			}
			if ($row) {
				return [[
					'id' => (int) $row['ID'],
					'name' => (string) $row['NAME'],
					'code' => (string) $row['CODE'],
					'type' => $entityType,
				]];
			}
			return [];
		}

		$table = $entityType === 'S' ? 'b_iblock_section' : 'b_iblock_element';
		$where = [
			'T.IBLOCK_ID = ' . (int) $iblockId,
		];
		if ($entityType === 'E') {
			$where[] = "T.ACTIVE = 'Y'";
			$where[] = '(T.WF_STATUS_ID IS NULL OR T.WF_STATUS_ID = 1)';
			$where[] = '(T.WF_PARENT_ELEMENT_ID IS NULL OR T.WF_PARENT_ELEMENT_ID = 0)';
		} else {
			$where[] = "T.ACTIVE = 'Y'";
		}

		$tokens = self::searchTokens($q);
		if ($tokens === []) {
			return [];
		}

		$tokenConds = [];
		foreach ($tokens as $token) {
			$like = Config::forLike($token);
			$tokenConds[] = '(T.NAME LIKE "%' . $like . '%" OR T.CODE LIKE "%' . $like . '%")';
		}
		$where[] = '(' . implode(' AND ', $tokenConds) . ')';

		// Релевантность: точное имя → начинается с запроса → все токены ближе к началу → короче имя
		$fullLike = Config::forLike($q);
		$scoreParts = [
			'(CASE WHEN LOWER(T.NAME) = LOWER("' . $DB->ForSql($q) . '") THEN 1000 ELSE 0 END)',
			'(CASE WHEN T.NAME LIKE "' . $fullLike . '%" THEN 400 ELSE 0 END)',
			'(CASE WHEN T.NAME LIKE "%' . $fullLike . '%" THEN 200 ELSE 0 END)',
			'(CASE WHEN T.CODE LIKE "%' . $fullLike . '%" THEN 100 ELSE 0 END)',
		];
		foreach ($tokens as $i => $token) {
			$like = Config::forLike($token);
			$w = max(10, 80 - ($i * 10));
			$scoreParts[] = '(CASE WHEN T.NAME LIKE "%' . $like . '%" THEN ' . $w . ' ELSE 0 END)';
		}
		$scoreSql = '(' . implode(' + ', $scoreParts) . ')';

		$sql = '
			SELECT T.ID, T.NAME, T.CODE, ' . $scoreSql . ' AS SCORE
			FROM ' . $table . ' T
			WHERE ' . implode(' AND ', $where) . '
			ORDER BY SCORE DESC, CHAR_LENGTH(T.NAME) ASC, T.NAME ASC
			LIMIT ' . (int) $limit;

		$res = $DB->Query($sql);
		while ($row = $res->Fetch()) {
			$out[] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'code' => (string) $row['CODE'],
				'type' => $entityType,
			];
		}
		return $out;
	}

	/**
	 * Токены поискового запроса (слова ≥ 2 символов, без пустых).
	 *
	 * @return string[]
	 */
	public static function searchTokens(string $q): array
	{
		$q = trim(preg_replace('/\s+/u', ' ', $q) ?? $q);
		if ($q === '') {
			return [];
		}
		$parts = preg_split('/[\s,;|]+/u', $q) ?: [];
		$out = [];
		foreach ($parts as $part) {
			$part = trim((string) $part);
			if ($part === '') {
				continue;
			}
			// короткие служебные отбрасываем, но оставляем латиницу брендов (ka, 3m и т.п. ≥ 2)
			if (mb_strlen($part) < 2) {
				continue;
			}
			$out[] = $part;
		}
		// если всё отфильтровали — ищем целой фразой
		if ($out === [] && $q !== '') {
			$out[] = $q;
		}
		return array_values(array_unique($out));
	}

	/**
	 * Paginated product list for name-check UI.
	 *
	 * @return array{items: array, total: int, page: int, page_size: int, pages: int}
	 */
	public static function listElementsForPhraseCheck(array $params): array
	{
		global $DB;

		$iblockId = Config::iblockId();
		$page = max(1, (int) ($params['page'] ?? 1));
		$pageSize = max(1, min(100, (int) ($params['page_size'] ?? 25)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo'); // all|empty|filled|long|skip|todo|country|country_todo
		$active = (string) ($params['active'] ?? 'Y');

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$phraseCol = UserFields::PHRASE_FIELD;
		$skipCol = UserFields::SKIP_FIELD;
		$phraseAtCol = UserFields::PHRASE_AT_FIELD;

		$where = ['BE.IBLOCK_ID = ' . (int) $iblockId];
		if ($active === 'Y' || $active === 'N') {
			$where[] = "BE.ACTIVE = '" . $DB->ForSql($active) . "'";
		}
		// Не в корзине
		$where[] = '(BE.WF_STATUS_ID IS NULL OR BE.WF_STATUS_ID = 1)';
		$where[] = '(BE.WF_PARENT_ELEMENT_ID IS NULL OR BE.WF_PARENT_ELEMENT_ID = 0)';

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BE', 'E', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		// skip / work filters
		if ($filterMode === 'skip') {
			$where[] = 'UTS.' . $skipCol . ' = 1';
		} elseif ($filterMode !== 'all') {
			$where[] = '(UTS.' . $skipCol . ' IS NULL OR UTS.' . $skipCol . ' = 0 OR UTS.' . $skipCol . ' = "")';
		}

		if ($filterMode === 'long' || $filterMode === 'todo') {
			$where[] = 'CHAR_LENGTH(BE.NAME) > 50';
		}
		if ($filterMode === 'empty' || $filterMode === 'todo' || $filterMode === 'country_todo') {
			$where[] = '(UTS.' . $phraseCol . ' IS NULL OR UTS.' . $phraseCol . ' = "")';
		} elseif ($filterMode === 'filled') {
			$where[] = '(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")';
		}

		if ($filterMode === 'country' || $filterMode === 'country_todo') {
			$where[] = CountryInName::sqlNameHasCountry('BE.NAME', $DB);
		}

		$sectionIds = self::sectionIdsFromParams($params);
		$branchSql = self::sqlElementInAnySectionSubtree('BE', $sectionIds, $iblockId);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		$whereSql = implode(' AND ', $where);
		$offset = ($page - 1) * $pageSize;

		$countSql = "
			SELECT COUNT(*) AS CNT
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
		";
		$countRow = $DB->Query($countSql)->Fetch();
		$total = (int) ($countRow['CNT'] ?? 0);

		$listSql = "
			SELECT
				BE.ID,
				BE.NAME,
				BE.CODE,
				BE.ACTIVE,
				UTS.{$phraseCol} AS TITLO_PHRASE,
				UTS.{$skipCol} AS TITLO_SKIP,
				UTS.{$phraseAtCol} AS TITLO_PHRASE_AT,
				UTS." . UserFields::NAME_ORIG_FIELD . " AS TITLO_NAME_ORIG
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
			ORDER BY BE.ID DESC
			LIMIT " . (int) $pageSize . ' OFFSET ' . (int) $offset . '
		';

		$items = [];
		$res = $DB->Query($listSql);
		while ($row = $res->Fetch()) {
			$name = (string) $row['NAME'];
			$phrase = trim((string) ($row['TITLO_PHRASE'] ?? ''));
			$skip = UserFields::isSkipValue($row['TITLO_SKIP'] ?? 0);
			$code = (string) $row['CODE'];
			$nameLen = mb_strlen($name);
			$hasCountry = CountryInName::contains($name);
			$phraseAt = UserFields::formatPhraseAt($row['TITLO_PHRASE_AT'] ?? null);
			$nameOrig = trim((string) ($row['TITLO_NAME_ORIG'] ?? ''));

			$items[] = [
				'id' => (int) $row['ID'],
				'name' => $name,
				'name_len' => $nameLen,
				'name_orig' => $nameOrig,
				'code' => $code,
				'active' => (string) $row['ACTIVE'],
				'titlo_phrase' => $phrase,
				'phrase_len' => mb_strlen($phrase),
				'phrase_at' => $phraseAt,
				'skip' => $skip,
				'has_country' => $hasCountry,
				'url' => '',
				'needs_short' => $nameLen > 50 && $phrase === '' && !$skip,
			];
		}

		$urlMap = UrlBuilder::mapElementUrls(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::product($item['code'], $id);
		}
		unset($item);

		$pages = $pageSize > 0 ? (int) max(1, (int) ceil($total / $pageSize)) : 1;
		if ($total === 0) {
			$pages = 1;
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'pages' => $pages,
		];
	}

	/**
	 * @param array{filter?:string,q?:string,active?:string} $params
	 * @return array{0:string,1:string} [whereSql, uts]
	 */
	protected static function phraseBulkElementWhere(array $params): array
	{
		global $DB;
		$iblockId = Config::iblockId();
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$active = (string) ($params['active'] ?? 'Y');

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$phraseCol = UserFields::PHRASE_FIELD;
		$skipCol = UserFields::SKIP_FIELD;

		$where = ['BE.IBLOCK_ID = ' . (int) $iblockId];
		if ($active === 'Y' || $active === 'N') {
			$where[] = "BE.ACTIVE = '" . $DB->ForSql($active) . "'";
		}
		$where[] = '(BE.WF_STATUS_ID IS NULL OR BE.WF_STATUS_ID = 1)';
		$where[] = '(BE.WF_PARENT_ELEMENT_ID IS NULL OR BE.WF_PARENT_ELEMENT_ID = 0)';

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BE', 'E', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		if ($filterMode === 'skip') {
			$where[] = 'UTS.' . $skipCol . ' = 1';
		} elseif ($filterMode !== 'all') {
			$where[] = '(UTS.' . $skipCol . ' IS NULL OR UTS.' . $skipCol . ' = 0 OR UTS.' . $skipCol . ' = "")';
		}

		if ($filterMode === 'long' || $filterMode === 'todo') {
			$where[] = 'CHAR_LENGTH(BE.NAME) > 50';
		}
		if ($filterMode === 'empty' || $filterMode === 'todo' || $filterMode === 'country_todo') {
			$where[] = '(UTS.' . $phraseCol . ' IS NULL OR UTS.' . $phraseCol . ' = "")';
		} elseif ($filterMode === 'filled') {
			$where[] = '1 = 0';
		}

		if ($filterMode === 'country' || $filterMode === 'country_todo') {
			$where[] = CountryInName::sqlNameHasCountry('BE.NAME', $DB);
		}

		$sectionIds = self::sectionIdsFromParams($params);
		$branchSql = self::sqlElementInAnySectionSubtree('BE', $sectionIds, $iblockId);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		return [implode(' AND ', $where), $uts];
	}

	public static function countElementsForPhraseBulk(array $params): int
	{
		global $DB;
		[$whereSql, $uts] = self::phraseBulkElementWhere($params);
		$row = $DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
		")->Fetch();
		return (int) ($row['CNT'] ?? 0);
	}

	/**
	 * ID+NAME+URL для массовой генерации фраз (без пагинации UI).
	 *
	 * @param array{filter?:string,q?:string,limit?:int,active?:string} $params
	 * @return array<int, array{id:int,name:string,url:string}>
	 */
	public static function listElementsForPhraseBulk(array $params): array
	{
		global $DB;

		$limit = max(1, min(PhraseBulk::MAX_LIMIT, (int) ($params['limit'] ?? 500)));
		[$whereSql, $uts] = self::phraseBulkElementWhere($params);

		$sql = "
			SELECT BE.ID, BE.NAME, BE.CODE
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
			ORDER BY BE.ID DESC
			LIMIT " . (int) $limit . '
		';

		$items = [];
		$res = $DB->Query($sql);
		while ($row = $res->Fetch()) {
			$code = (string) $row['CODE'];
			$items[] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'code' => $code,
				'url' => '',
			];
		}
		$urlMap = UrlBuilder::mapElementUrls(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::product($item['code'], $id);
			unset($item['code']);
		}
		unset($item);
		return $items;
	}

	/**
	 * Пагинированный список категорий для проверки названий.
	 *
	 * @return array{items: array, total: int, page: int, page_size: int, pages: int}
	 */
	public static function listSectionsForPhraseCheck(array $params): array
	{
		global $DB;

		$iblockId = Config::iblockId();
		$page = max(1, (int) ($params['page'] ?? 1));
		$pageSize = max(1, min(100, (int) ($params['page_size'] ?? 25)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$active = (string) ($params['active'] ?? 'Y');

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$phraseCol = UserFields::PHRASE_FIELD;
		$skipCol = UserFields::SKIP_FIELD;
		$phraseAtCol = UserFields::PHRASE_AT_FIELD;

		$where = ['BS.IBLOCK_ID = ' . (int) $iblockId];
		if ($active === 'Y' || $active === 'N') {
			$where[] = "BS.ACTIVE = '" . $DB->ForSql($active) . "'";
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BS', 'S', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		if ($filterMode === 'skip') {
			$where[] = 'UTS.' . $skipCol . ' = 1';
		} elseif ($filterMode !== 'all') {
			$where[] = '(UTS.' . $skipCol . ' IS NULL OR UTS.' . $skipCol . ' = 0 OR UTS.' . $skipCol . ' = "")';
		}

		if ($filterMode === 'long' || $filterMode === 'todo') {
			$where[] = 'CHAR_LENGTH(BS.NAME) > 50';
		}
		if ($filterMode === 'empty' || $filterMode === 'todo' || $filterMode === 'country_todo') {
			$where[] = '(UTS.' . $phraseCol . ' IS NULL OR UTS.' . $phraseCol . ' = "")';
		} elseif ($filterMode === 'filled') {
			$where[] = '(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")';
		}

		if ($filterMode === 'country' || $filterMode === 'country_todo') {
			$where[] = CountryInName::sqlNameHasCountry('BS.NAME', $DB);
		}

		$sectionIds = self::sectionIdsFromParams($params);
		$branchSql = self::sqlSectionInAnySubtree($sectionIds);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		$whereSql = implode(' AND ', $where);
		$offset = ($page - 1) * $pageSize;

		$countSql = "
			SELECT COUNT(*) AS CNT
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			WHERE {$whereSql}
		";
		$countRow = $DB->Query($countSql)->Fetch();
		$total = (int) ($countRow['CNT'] ?? 0);

		$listSql = "
			SELECT
				BS.ID,
				BS.NAME,
				BS.CODE,
				BS.ACTIVE,
				UTS.{$phraseCol} AS TITLO_PHRASE,
				UTS.{$skipCol} AS TITLO_SKIP,
				UTS.{$phraseAtCol} AS TITLO_PHRASE_AT,
				UTS." . UserFields::NAME_ORIG_FIELD . " AS TITLO_NAME_ORIG
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			WHERE {$whereSql}
			ORDER BY BS.ID DESC
			LIMIT " . (int) $pageSize . ' OFFSET ' . (int) $offset . '
		';

		$items = [];
		$res = $DB->Query($listSql);
		while ($row = $res->Fetch()) {
			$name = (string) $row['NAME'];
			$phrase = trim((string) ($row['TITLO_PHRASE'] ?? ''));
			$skip = UserFields::isSkipValue($row['TITLO_SKIP'] ?? 0);
			$code = (string) $row['CODE'];
			$nameLen = mb_strlen($name);
			$hasCountry = CountryInName::contains($name);
			$phraseAt = UserFields::formatPhraseAt($row['TITLO_PHRASE_AT'] ?? null);
			$nameOrig = trim((string) ($row['TITLO_NAME_ORIG'] ?? ''));

			$items[] = [
				'id' => (int) $row['ID'],
				'name' => $name,
				'name_len' => $nameLen,
				'name_orig' => $nameOrig,
				'code' => $code,
				'active' => (string) $row['ACTIVE'],
				'titlo_phrase' => $phrase,
				'phrase_len' => mb_strlen($phrase),
				'phrase_at' => $phraseAt,
				'skip' => $skip,
				'has_country' => $hasCountry,
				'url' => '',
				'needs_short' => $nameLen > 50 && $phrase === '' && !$skip,
			];
		}

		$urlMap = UrlBuilder::mapSectionUrls(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::category($item['code'], $id);
		}
		unset($item);

		$pages = $pageSize > 0 ? (int) max(1, (int) ceil($total / $pageSize)) : 1;
		if ($total === 0) {
			$pages = 1;
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'pages' => $pages,
		];
	}

	/**
	 * @param array{filter?:string,q?:string,active?:string} $params
	 * @return array{0:string,1:string}
	 */
	protected static function phraseBulkSectionWhere(array $params): array
	{
		global $DB;
		$iblockId = Config::iblockId();
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$active = (string) ($params['active'] ?? 'Y');

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$phraseCol = UserFields::PHRASE_FIELD;
		$skipCol = UserFields::SKIP_FIELD;

		$where = ['BS.IBLOCK_ID = ' . (int) $iblockId];
		if ($active === 'Y' || $active === 'N') {
			$where[] = "BS.ACTIVE = '" . $DB->ForSql($active) . "'";
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BS', 'S', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		if ($filterMode === 'skip') {
			$where[] = 'UTS.' . $skipCol . ' = 1';
		} elseif ($filterMode !== 'all') {
			$where[] = '(UTS.' . $skipCol . ' IS NULL OR UTS.' . $skipCol . ' = 0 OR UTS.' . $skipCol . ' = "")';
		}

		if ($filterMode === 'long' || $filterMode === 'todo') {
			$where[] = 'CHAR_LENGTH(BS.NAME) > 50';
		}
		if ($filterMode === 'empty' || $filterMode === 'todo' || $filterMode === 'country_todo') {
			$where[] = '(UTS.' . $phraseCol . ' IS NULL OR UTS.' . $phraseCol . ' = "")';
		} elseif ($filterMode === 'filled') {
			$where[] = '1 = 0';
		}

		if ($filterMode === 'country' || $filterMode === 'country_todo') {
			$where[] = CountryInName::sqlNameHasCountry('BS.NAME', $DB);
		}

		$sectionIds = self::sectionIdsFromParams($params);
		$branchSql = self::sqlSectionInAnySubtree($sectionIds);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		return [implode(' AND ', $where), $uts];
	}

	public static function countSectionsForPhraseBulk(array $params): int
	{
		global $DB;
		[$whereSql, $uts] = self::phraseBulkSectionWhere($params);
		$row = $DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			WHERE {$whereSql}
		")->Fetch();
		return (int) ($row['CNT'] ?? 0);
	}

	/**
	 * ID+NAME+URL категорий для массовой генерации фраз.
	 *
	 * @param array{filter?:string,q?:string,limit?:int,active?:string} $params
	 * @return array<int, array{id:int,name:string,url:string}>
	 */
	public static function listSectionsForPhraseBulk(array $params): array
	{
		global $DB;

		$limit = max(1, min(PhraseBulk::MAX_LIMIT, (int) ($params['limit'] ?? 500)));
		[$whereSql, $uts] = self::phraseBulkSectionWhere($params);

		$sql = "
			SELECT BS.ID, BS.NAME, BS.CODE
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			WHERE {$whereSql}
			ORDER BY BS.ID DESC
			LIMIT " . (int) $limit . '
		';

		$items = [];
		$res = $DB->Query($sql);
		while ($row = $res->Fetch()) {
			$code = (string) $row['CODE'];
			$items[] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'code' => $code,
				'url' => '',
			];
		}
		$urlMap = UrlBuilder::mapSectionUrls(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::category($item['code'], $id);
			unset($item['code']);
		}
		unset($item);
		return $items;
	}

	public static function saveElementPhrase(int $id, string $phrase, ?bool $skip = null): bool
	{
		if (!Config::elementBelongsToCatalog($id)) {
			return false;
		}
		$phrase = trim($phrase);
		$max = UserFields::PHRASE_MAX_LEN;
		if (mb_strlen($phrase) > $max) {
			$phrase = rtrim(mb_substr($phrase, 0, $max));
		}

		$fields = [
			UserFields::PHRASE_FIELD => $phrase,
		];
		if ($skip !== null) {
			$fields[UserFields::SKIP_FIELD] = $skip ? 1 : 0;
		}

		// CIBlockElement::Update для UF часто возвращает true, но b_uts_* не трогает.
		$ok = self::updateElementUserFields($id, $fields);
		if ($ok) {
			// datetime UF через UserFieldManager чувствителен к формату сайта — пишем SQL.
			self::writePhraseAtSql($id, $phrase !== '' ? date('Y-m-d H:i:s') : null);
			\CIBlock::clearIblockTagCache(Config::iblockId());
		}
		return $ok;
	}

	/**
	 * Короткая фраза из UF_TITLO_PHRASE (b_uts_*), надёжнее GetList.
	 */
	public static function getElementPhrase(int $id): string
	{
		if ($id <= 0) {
			return '';
		}
		global $DB;
		$iblockId = Config::iblockId();
		if ($iblockId <= 0) {
			return '';
		}
		$col = UserFields::PHRASE_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$row = $DB->Query(
			'SELECT ' . $col . ' AS PHRASE FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id
		)->Fetch();
		return trim((string) ($row['PHRASE'] ?? ''));
	}

	/**
	 * Дата последней проработки названия (формат d.m.Y H:i).
	 */
	public static function getElementPhraseAt(int $id): string
	{
		if ($id <= 0) {
			return '';
		}
		global $DB;
		$iblockId = Config::iblockId();
		$col = UserFields::PHRASE_AT_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$row = $DB->Query(
			'SELECT ' . $col . ' AS PHRASE_AT FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id
		)->Fetch();
		return UserFields::formatPhraseAt($row['PHRASE_AT'] ?? null);
	}

	protected static function writePhraseAtSql(int $id, ?string $mysqlDatetime): void
	{
		if ($id <= 0) {
			return;
		}
		global $DB;
		$iblockId = Config::iblockId();
		$col = UserFields::PHRASE_AT_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$valSql = $mysqlDatetime === null || $mysqlDatetime === ''
			? 'NULL'
			: "'" . $DB->ForSql($mysqlDatetime) . "'";

		$row = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();
		if ($row) {
			$DB->Query('UPDATE ' . $uts . ' SET ' . $col . ' = ' . $valSql . ' WHERE VALUE_ID = ' . (int) $id);
			return;
		}
		$DB->Query(
			'INSERT INTO ' . $uts . ' (VALUE_ID, ' . $col . ') VALUES (' . (int) $id . ', ' . $valSql . ')'
		);
	}

	public static function saveElementSkip(int $id, bool $skip): bool
	{
		if (!Config::elementBelongsToCatalog($id)) {
			return false;
		}
		$ok = self::updateElementUserFields($id, [
			UserFields::SKIP_FIELD => $skip ? 1 : 0,
		]);
		if ($ok) {
			\CIBlock::clearIblockTagCache(Config::iblockId());
		}
		return $ok;
	}

	/**
	 * Заменить NAME короткой фразой. Оригинал один раз пишется в UF_TITLO_NAME_ORIG.
	 *
	 * @return array{ok:bool,error?:string,name?:string,name_orig?:string,phrase?:string}
	 */
	public static function applyPhraseToName(string $entityType, int $id, string $phrase = ''): array
	{
		UserFields::ensurePhraseField();
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$id = (int) $id;
		if ($id <= 0) {
			return ['ok' => false, 'error' => 'entity_id required'];
		}
		$belongs = $entityType === 'S'
			? Config::sectionBelongsToCatalog($id)
			: Config::elementBelongsToCatalog($id);
		if (!$belongs) {
			return ['ok' => false, 'error' => 'entity not in catalog'];
		}

		$phrase = trim($phrase);
		if ($phrase === '') {
			$phrase = $entityType === 'S'
				? self::getSectionPhrase($id)
				: self::getElementPhrase($id);
		}
		if ($entityType === 'S') {
			$phrase = self::normalizeSectionPhrase($phrase);
		} else {
			$max = UserFields::PHRASE_MAX_LEN;
			if (mb_strlen($phrase) > $max) {
				$phrase = rtrim(mb_substr($phrase, 0, $max));
			}
		}
		if ($phrase === '') {
			return ['ok' => false, 'error' => 'Сначала укажите короткую фразу'];
		}
		if (mb_strlen($phrase) > 255) {
			$phrase = rtrim(mb_substr($phrase, 0, 255));
		}

		$current = $entityType === 'S'
			? self::getSectionNameAndOrig($id)
			: self::getElementNameAndOrig($id);
		if ($current === null) {
			return ['ok' => false, 'error' => 'not found'];
		}

		$name = $current['name'];
		$nameOrig = $current['name_orig'];

		if ($name === $phrase) {
			// всё равно синхронизируем UF-фразу
			if ($entityType === 'S') {
				self::saveSectionPhrase($id, $phrase, null);
			} else {
				self::saveElementPhrase($id, $phrase, null);
			}
			return [
				'ok' => true,
				'name' => $name,
				'name_orig' => $nameOrig,
				'phrase' => $phrase,
				'unchanged' => true,
			];
		}

		if ($nameOrig === '') {
			$nameOrig = $name;
			$ufOk = $entityType === 'S'
				? self::updateSectionUserFields($id, [UserFields::NAME_ORIG_FIELD => $nameOrig])
				: self::updateElementUserFields($id, [UserFields::NAME_ORIG_FIELD => $nameOrig]);
			if (!$ufOk) {
				return ['ok' => false, 'error' => 'Не удалось сохранить оригинал NAME'];
			}
		}

		if ($entityType === 'S') {
			$sec = new \CIBlockSection();
			$ok = (bool) $sec->Update($id, ['NAME' => $phrase]);
			$err = $sec->LAST_ERROR ?: '';
		} else {
			$el = new \CIBlockElement();
			$ok = (bool) $el->Update($id, ['NAME' => $phrase]);
			$err = $el->LAST_ERROR ?: '';
		}
		if (!$ok) {
			return ['ok' => false, 'error' => $err !== '' ? strip_tags($err) : 'Update NAME failed'];
		}

		if ($entityType === 'S') {
			self::saveSectionPhrase($id, $phrase, null);
		} else {
			self::saveElementPhrase($id, $phrase, null);
		}

		\CIBlock::clearIblockTagCache(Config::iblockId());
		AuditLog::write('apply_phrase_to_name', [
			'entity_type' => $entityType,
			'entity_id' => $id,
			'from' => $name,
			'to' => $phrase,
			'name_orig' => $nameOrig,
		]);

		return [
			'ok' => true,
			'name' => $phrase,
			'name_orig' => $nameOrig,
			'phrase' => $phrase,
		];
	}

	/**
	 * Вернуть NAME из UF_TITLO_NAME_ORIG.
	 *
	 * @return array{ok:bool,error?:string,name?:string,name_orig?:string}
	 */
	public static function restoreOriginalName(string $entityType, int $id): array
	{
		UserFields::ensurePhraseField();
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		$id = (int) $id;
		if ($id <= 0) {
			return ['ok' => false, 'error' => 'entity_id required'];
		}
		$belongs = $entityType === 'S'
			? Config::sectionBelongsToCatalog($id)
			: Config::elementBelongsToCatalog($id);
		if (!$belongs) {
			return ['ok' => false, 'error' => 'entity not in catalog'];
		}

		$current = $entityType === 'S'
			? self::getSectionNameAndOrig($id)
			: self::getElementNameAndOrig($id);
		if ($current === null) {
			return ['ok' => false, 'error' => 'not found'];
		}
		$nameOrig = $current['name_orig'];
		if ($nameOrig === '') {
			return ['ok' => false, 'error' => 'Оригинал NAME не сохранён'];
		}
		if ($current['name'] === $nameOrig) {
			return [
				'ok' => true,
				'name' => $current['name'],
				'name_orig' => $nameOrig,
				'unchanged' => true,
			];
		}

		if ($entityType === 'S') {
			$sec = new \CIBlockSection();
			$ok = (bool) $sec->Update($id, ['NAME' => $nameOrig]);
			$err = $sec->LAST_ERROR ?: '';
		} else {
			$el = new \CIBlockElement();
			$ok = (bool) $el->Update($id, ['NAME' => $nameOrig]);
			$err = $el->LAST_ERROR ?: '';
		}
		if (!$ok) {
			return ['ok' => false, 'error' => $err !== '' ? strip_tags($err) : 'Update NAME failed'];
		}

		\CIBlock::clearIblockTagCache(Config::iblockId());
		AuditLog::write('restore_original_name', [
			'entity_type' => $entityType,
			'entity_id' => $id,
			'from' => $current['name'],
			'to' => $nameOrig,
		]);

		return [
			'ok' => true,
			'name' => $nameOrig,
			'name_orig' => $nameOrig,
		];
	}

	/**
	 * @return array{name:string,name_orig:string}|null
	 */
	protected static function getElementNameAndOrig(int $id): ?array
	{
		global $DB;
		$iblockId = Config::iblockId();
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$col = UserFields::NAME_ORIG_FIELD;
		$row = $DB->Query(
			'SELECT BE.NAME, UTS.' . $col . ' AS NAME_ORIG
			FROM b_iblock_element BE
			LEFT JOIN ' . $uts . ' UTS ON UTS.VALUE_ID = BE.ID
			WHERE BE.ID = ' . (int) $id . ' AND BE.IBLOCK_ID = ' . (int) $iblockId . '
			LIMIT 1'
		)->Fetch();
		if (!$row) {
			return null;
		}
		return [
			'name' => (string) ($row['NAME'] ?? ''),
			'name_orig' => trim((string) ($row['NAME_ORIG'] ?? '')),
		];
	}

	/**
	 * @return array{name:string,name_orig:string}|null
	 */
	protected static function getSectionNameAndOrig(int $id): ?array
	{
		global $DB;
		$iblockId = Config::iblockId();
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$col = UserFields::NAME_ORIG_FIELD;
		$row = $DB->Query(
			'SELECT BS.NAME, UTS.' . $col . ' AS NAME_ORIG
			FROM b_iblock_section BS
			LEFT JOIN ' . $uts . ' UTS ON UTS.VALUE_ID = BS.ID
			WHERE BS.ID = ' . (int) $id . ' AND BS.IBLOCK_ID = ' . (int) $iblockId . '
			LIMIT 1'
		)->Fetch();
		if (!$row) {
			return null;
		}
		return [
			'name' => (string) ($row['NAME'] ?? ''),
			'name_orig' => trim((string) ($row['NAME_ORIG'] ?? '')),
		];
	}

	/**
	 * Надёжная запись UF элемента инфоблока в b_uts_iblock_*_element.
	 *
	 * @param array<string, mixed> $fields
	 */
	protected static function updateElementUserFields(int $id, array $fields): bool
	{
		if ($id <= 0 || $fields === []) {
			return false;
		}

		$iblockId = Config::iblockId();
		$entityId = 'IBLOCK_' . $iblockId . '_ELEMENT';

		global $USER_FIELD_MANAGER;
		if (is_object($USER_FIELD_MANAGER)) {
			$USER_FIELD_MANAGER->Update($entityId, $id, $fields);
		}

		// Проверяем факт записи — Update UF тоже бывает «тихим».
		global $DB;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$row = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();

		$setParts = [];
		foreach ($fields as $col => $val) {
			if (!preg_match('/^UF_[A-Z0-9_]+$/', $col)) {
				continue;
			}
			if ($val === null) {
				$setParts[] = $col . ' = NULL';
			} elseif (is_int($val) || (is_string($val) && ctype_digit($val))) {
				$setParts[] = $col . ' = ' . (int) $val;
			} else {
				$setParts[] = $col . " = '" . $DB->ForSql((string) $val) . "'";
			}
		}
		if ($setParts === []) {
			return false;
		}

		if ($row) {
			$sql = 'UPDATE ' . $uts . ' SET ' . implode(', ', $setParts) . ' WHERE VALUE_ID = ' . (int) $id;
			$DB->Query($sql);
		} else {
			$cols = ['VALUE_ID'];
			$vals = [(string) (int) $id];
			foreach ($fields as $col => $val) {
				if (!preg_match('/^UF_[A-Z0-9_]+$/', $col)) {
					continue;
				}
				$cols[] = $col;
				if ($val === null) {
					$vals[] = 'NULL';
				} elseif (is_int($val) || (is_string($val) && ctype_digit($val))) {
					$vals[] = (string) (int) $val;
				} else {
					$vals[] = "'" . $DB->ForSql((string) $val) . "'";
				}
			}
			$sql = 'INSERT INTO ' . $uts . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
			$DB->Query($sql);
		}

		$check = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();
		return (bool) $check;
	}

	public static function saveSectionPhrase(int $id, string $phrase, ?bool $skip = null): bool
	{
		if (!Config::sectionBelongsToCatalog($id)) {
			return false;
		}
		$phrase = self::normalizeSectionPhrase($phrase);

		$fields = [
			UserFields::PHRASE_FIELD => $phrase,
		];
		if ($skip !== null) {
			$fields[UserFields::SKIP_FIELD] = $skip ? 1 : 0;
		}

		$ok = self::updateSectionUserFields($id, $fields);
		if ($ok) {
			self::writeSectionPhraseAtSql($id, $phrase !== '' ? date('Y-m-d H:i:s') : null);
			\CIBlock::clearIblockTagCache(Config::iblockId());
		}
		return $ok;
	}

	/**
	 * Категории: тип/уточнение/бренд важнее «купить».
	 * «купить» добавляем в конец только если влезает в лимит без обрезания базы.
	 * Пустая фраза = сброс в непроработанные.
	 */
	public static function normalizeSectionPhrase(string $phrase): string
	{
		$phrase = trim(preg_replace('/\s+/u', ' ', trim($phrase)));
		if ($phrase === '') {
			return '';
		}

		$max = UserFields::PHRASE_MAX_LEN;
		$hadKupit = (bool) preg_match('/\bкупить\b/ui', $phrase);
		$base = trim(preg_replace('/\bкупить\b/ui', '', $phrase));
		$base = trim(preg_replace('/\s+/u', ' ', $base));
		$base = trim($base, " \t\n\r\0\x0B,.;:!-–—");
		if ($base === '') {
			return $hadKupit ? 'купить' : '';
		}

		$base = self::cutPhraseAtWord($base, $max);
		$suffix = ' купить';
		if (mb_strlen($base) + mb_strlen($suffix) <= $max) {
			return $base . $suffix;
		}
		// Не влезает «купить» — оставляем смысл целиком, без насильственной обрезки ради суффикса.
		return $base;
	}

	/** Обрезка по границе слова, без середины слова. */
	protected static function cutPhraseAtWord(string $text, int $maxLen): string
	{
		$text = trim($text);
		if ($maxLen < 1) {
			return '';
		}
		if (mb_strlen($text) <= $maxLen) {
			return $text;
		}
		$cut = rtrim(mb_substr($text, 0, $maxLen));
		$space = mb_strrpos($cut, ' ');
		if ($space !== false && $space >= 8) {
			$cut = rtrim(mb_substr($cut, 0, $space));
		}
		return rtrim($cut, " \t,.;:!-–—");
	}

	public static function getSectionPhrase(int $id): string
	{
		if ($id <= 0) {
			return '';
		}
		global $DB;
		$iblockId = Config::iblockId();
		if ($iblockId <= 0) {
			return '';
		}
		$col = UserFields::PHRASE_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$row = $DB->Query(
			'SELECT ' . $col . ' AS PHRASE FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id
		)->Fetch();
		return trim((string) ($row['PHRASE'] ?? ''));
	}

	public static function getSectionPhraseAt(int $id): string
	{
		if ($id <= 0) {
			return '';
		}
		global $DB;
		$iblockId = Config::iblockId();
		$col = UserFields::PHRASE_AT_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$row = $DB->Query(
			'SELECT ' . $col . ' AS PHRASE_AT FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id
		)->Fetch();
		return UserFields::formatPhraseAt($row['PHRASE_AT'] ?? null);
	}

	protected static function writeSectionPhraseAtSql(int $id, ?string $mysqlDatetime): void
	{
		if ($id <= 0) {
			return;
		}
		global $DB;
		$iblockId = Config::iblockId();
		$col = UserFields::PHRASE_AT_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$valSql = $mysqlDatetime === null || $mysqlDatetime === ''
			? 'NULL'
			: "'" . $DB->ForSql($mysqlDatetime) . "'";

		$row = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();
		if ($row) {
			$DB->Query('UPDATE ' . $uts . ' SET ' . $col . ' = ' . $valSql . ' WHERE VALUE_ID = ' . (int) $id);
			return;
		}
		$DB->Query(
			'INSERT INTO ' . $uts . ' (VALUE_ID, ' . $col . ') VALUES (' . (int) $id . ', ' . $valSql . ')'
		);
	}

	public static function saveSectionSkip(int $id, bool $skip): bool
	{
		if (!Config::sectionBelongsToCatalog($id)) {
			return false;
		}
		$ok = self::updateSectionUserFields($id, [
			UserFields::SKIP_FIELD => $skip ? 1 : 0,
		]);
		if ($ok) {
			\CIBlock::clearIblockTagCache(Config::iblockId());
		}
		return $ok;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	protected static function updateSectionUserFields(int $id, array $fields): bool
	{
		if ($id <= 0 || $fields === []) {
			return false;
		}

		$iblockId = Config::iblockId();
		$entityId = 'IBLOCK_' . $iblockId . '_SECTION';

		global $USER_FIELD_MANAGER;
		if (is_object($USER_FIELD_MANAGER)) {
			$USER_FIELD_MANAGER->Update($entityId, $id, $fields);
		}

		global $DB;
		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$row = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();

		$setParts = [];
		foreach ($fields as $col => $val) {
			if (!preg_match('/^UF_[A-Z0-9_]+$/', $col)) {
				continue;
			}
			if ($val === null) {
				$setParts[] = $col . ' = NULL';
			} elseif (is_int($val) || (is_string($val) && ctype_digit($val))) {
				$setParts[] = $col . ' = ' . (int) $val;
			} else {
				$setParts[] = $col . " = '" . $DB->ForSql((string) $val) . "'";
			}
		}
		if ($setParts === []) {
			return false;
		}

		if ($row) {
			$DB->Query('UPDATE ' . $uts . ' SET ' . implode(', ', $setParts) . ' WHERE VALUE_ID = ' . (int) $id);
		} else {
			$cols = ['VALUE_ID'];
			$vals = [(string) (int) $id];
			foreach ($fields as $col => $val) {
				if (!preg_match('/^UF_[A-Z0-9_]+$/', $col)) {
					continue;
				}
				$cols[] = $col;
				if ($val === null) {
					$vals[] = 'NULL';
				} elseif (is_int($val) || (is_string($val) && ctype_digit($val))) {
					$vals[] = (string) (int) $val;
				} else {
					$vals[] = "'" . $DB->ForSql((string) $val) . "'";
				}
			}
			$DB->Query('INSERT INTO ' . $uts . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')');
		}

		$check = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();
		return (bool) $check;
	}

	public static function saveElementTexts(int $id, ?string $preview, ?string $detail): bool
	{
		if (!Config::elementBelongsToCatalog($id)) {
			return false;
		}
		$ok = true;
		$wrote = false;
		if ($preview !== null) {
			$wrote = true;
			$ok = self::writeCatalogFieldValue(
				'E',
				$id,
				Config::previewTextField(),
				$preview,
				self::catalogTextLooksLikeHtml($preview)
			) && $ok;
		}
		if ($detail !== null) {
			$wrote = true;
			$ok = self::writeCatalogFieldValue('E', $id, Config::detailTextField(), $detail, true) && $ok;
		}
		if (!$wrote) {
			return false;
		}
		if ($ok) {
			self::flushPublicPageCache($id, 'E');
		}
		return $ok;
	}

	/**
	 * Публичная карточка кешируется отдельно от БД.
	 * catalog: CACHE_TYPE=Y / CACHE_TIME=36000000 — clearIblockTagCache это не сбрасывает.
	 * Плюс композит html_pages. Без сброса повторный анализ видит старый HTML и тот же балл.
	 */
	public static function flushPublicPageCache(int $entityId, string $entityType = 'E', ?string $publicUrl = null): void
	{
		$iblockId = Config::iblockId();
		if ($iblockId > 0) {
			\CIBlock::clearIblockTagCache($iblockId);
		}

		if (class_exists('\\CBitrixComponent')) {
			\CBitrixComponent::clearComponentCache('bitrix:catalog');
			\CBitrixComponent::clearComponentCache('bitrix:catalog.element');
			\CBitrixComponent::clearComponentCache('bitrix:catalog.section');
		}

		if ($publicUrl === null || $publicUrl === '') {
			if ($entityType === 'S') {
				$entity = self::findSection($entityId);
			} else {
				$entity = self::findElement($entityId);
			}
			$publicUrl = (string) ($entity['url'] ?? '');
		}
		self::deleteCompositePage($publicUrl);
	}

	protected static function siteDocumentRoot(): string
	{
		$doc = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
		if ($doc !== '' && is_dir($doc . '/bitrix/html_pages')) {
			return $doc;
		}
		// Агент Bitrix иногда без DOCUMENT_ROOT. lib → module → modules → local → корень сайта.
		$guess = dirname(__DIR__, 4);
		if (is_dir($guess . '/bitrix/html_pages')) {
			return $guess;
		}

		return $doc;
	}

	protected static function deleteCompositePage(string $publicUrl): void
	{
		$path = parse_url($publicUrl, PHP_URL_PATH);
		if (!is_string($path) || $path === '' || $path === '/') {
			return;
		}
		$path = '/' . trim($path, '/');

		$host = parse_url($publicUrl, PHP_URL_HOST);
		$host = is_string($host) ? $host : '';
		if ($host !== '' && class_exists('\\Bitrix\\Main\\Composite\\Helper')) {
			try {
				\Bitrix\Main\Composite\Helper::delete($host, $path . '/');
			} catch (\Throwable $e) {
				// версия ядра может отличаться сигнатурой — ниже файловый fallback
			}
		}

		$doc = self::siteDocumentRoot();
		$base = $doc . '/bitrix/html_pages';
		if ($doc === '' || !is_dir($base)) {
			return;
		}
		$hosts = @scandir($base);
		if (!is_array($hosts)) {
			return;
		}
		foreach ($hosts as $hostDir) {
			if ($hostDir === '.' || $hostDir === '..' || $hostDir === '') {
				continue;
			}
			$target = $base . '/' . $hostDir . $path;
			foreach ([$target . '@.html', $target . '/index@.html', $target . '.html'] as $file) {
				if (is_file($file)) {
					@unlink($file);
				}
			}
			if (is_dir($target)) {
				self::rrmdir($target);
			}
		}
	}

	protected static function rrmdir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$items = @scandir($dir);
		if (!is_array($items)) {
			return;
		}
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$full = $dir . '/' . $item;
			if (is_dir($full)) {
				self::rrmdir($full);
			} else {
				@unlink($full);
			}
		}
		@rmdir($dir);
	}

	/**
	 * Дерево активных разделов каталога для select (порядок LEFT_MARGIN).
	 *
	 * @return array<int, array{id:int,name:string,depth:int,label:string}>
	 */
	public static function listSectionTreeForSelect(): array
	{
		$iblockId = Config::iblockId();
		if ($iblockId <= 0) {
			return [];
		}
		$res = \CIBlockSection::GetList(
			['LEFT_MARGIN' => 'ASC'],
			['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'N'],
			false,
			['ID', 'NAME', 'DEPTH_LEVEL']
		);
		$out = [];
		while ($row = $res->Fetch()) {
			$depth = max(1, (int) ($row['DEPTH_LEVEL'] ?? 1));
			$name = (string) ($row['NAME'] ?? '');
			$pad = $depth > 1 ? str_repeat('— ', $depth - 1) : '';
			$out[] = [
				'id' => (int) $row['ID'],
				'name' => $name,
				'depth' => $depth,
				'label' => $pad . $name,
			];
		}
		return $out;
	}

	/**
	 * Нормализация списка ID разделов из GET/POST (CSV, JSON, массив, одиночный int).
	 *
	 * @param mixed $raw
	 * @return int[] уникальные ID > 0
	 */
	public static function normalizeSectionIds($raw): array
	{
		if ($raw === null || $raw === '' || $raw === []) {
			return [];
		}
		if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
			$id = (int) $raw;
			return $id > 0 ? [$id] : [];
		}
		if (is_string($raw)) {
			$trim = trim($raw);
			if ($trim === '') {
				return [];
			}
			if ($trim[0] === '[') {
				$decoded = json_decode($trim, true);
				$raw = is_array($decoded) ? $decoded : [];
			} else {
				$raw = preg_split('/[\s,;]+/', $trim) ?: [];
			}
		}
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $v) {
			$id = (int) $v;
			if ($id > 0) {
				$out[$id] = $id;
			}
		}
		return array_values($out);
	}

	/**
	 * Извлечь section_ids из params (поддержка section_ids + legacy section_id).
	 *
	 * @param array $params
	 * @return int[]
	 */
	public static function sectionIdsFromParams(array $params): array
	{
		if (array_key_exists('section_ids', $params) && $params['section_ids'] !== null && $params['section_ids'] !== '') {
			$ids = self::normalizeSectionIds($params['section_ids']);
			if ($ids !== []) {
				return $ids;
			}
		}
		return self::normalizeSectionIds($params['section_id'] ?? 0);
	}

	/**
	 * Границы поддерева раздела (LEFT_MARGIN / RIGHT_MARGIN) в каталоге модуля.
	 *
	 * @return array{left:int,right:int}|null
	 */
	public static function getSectionSubtreeMargins(int $sectionId): ?array
	{
		$sectionId = (int) $sectionId;
		$iblockId = Config::iblockId();
		if ($sectionId <= 0 || $iblockId <= 0 || !Config::sectionBelongsToCatalog($sectionId)) {
			return null;
		}
		global $DB;
		$row = $DB->Query(
			'SELECT LEFT_MARGIN, RIGHT_MARGIN FROM b_iblock_section'
			. ' WHERE ID = ' . $sectionId . ' AND IBLOCK_ID = ' . (int) $iblockId
			. ' LIMIT 1'
		)->Fetch();
		if (!$row) {
			return null;
		}
		$left = (int) ($row['LEFT_MARGIN'] ?? 0);
		$right = (int) ($row['RIGHT_MARGIN'] ?? 0);
		if ($left <= 0 || $right <= $left) {
			return null;
		}
		return ['left' => $left, 'right' => $right];
	}

	/**
	 * SQL-условие: товар привязан к разделу ветки (основной или доп. через b_iblock_section_element).
	 */
	public static function sqlElementInSectionSubtree(string $elementAlias, int $left, int $right, int $iblockId): string
	{
		$alias = preg_replace('#[^A-Za-z0-9_]#', '', $elementAlias) ?: 'BE';
		$iblockId = (int) $iblockId;
		$left = (int) $left;
		$right = (int) $right;
		return '(
			EXISTS (
				SELECT 1 FROM b_iblock_section_element BSE
				INNER JOIN b_iblock_section BSS ON BSS.ID = BSE.IBLOCK_SECTION_ID AND BSS.IBLOCK_ID = ' . $iblockId . '
				WHERE BSE.IBLOCK_ELEMENT_ID = ' . $alias . '.ID
				  AND BSS.LEFT_MARGIN >= ' . $left . '
				  AND BSS.RIGHT_MARGIN <= ' . $right . '
			)
			OR EXISTS (
				SELECT 1 FROM b_iblock_section BSS2
				WHERE BSS2.ID = ' . $alias . '.IBLOCK_SECTION_ID
				  AND BSS2.IBLOCK_ID = ' . $iblockId . '
				  AND BSS2.LEFT_MARGIN >= ' . $left . '
				  AND BSS2.RIGHT_MARGIN <= ' . $right . '
			)
		)';
	}

	/**
	 * OR по нескольким веткам каталога для товаров.
	 *
	 * @param int[] $sectionIds
	 */
	public static function sqlElementInAnySectionSubtree(string $elementAlias, array $sectionIds, int $iblockId): ?string
	{
		$parts = [];
		foreach (self::normalizeSectionIds($sectionIds) as $sectionId) {
			$margins = self::getSectionSubtreeMargins($sectionId);
			if ($margins !== null) {
				$parts[] = self::sqlElementInSectionSubtree(
					$elementAlias,
					$margins['left'],
					$margins['right'],
					$iblockId
				);
			}
		}
		if ($parts === []) {
			return null;
		}
		if (count($parts) === 1) {
			return $parts[0];
		}
		return '(' . implode(' OR ', $parts) . ')';
	}

	/**
	 * OR по нескольким веткам для списка категорий (LEFT/RIGHT margin).
	 *
	 * @param int[] $sectionIds
	 */
	public static function sqlSectionInAnySubtree(array $sectionIds): ?string
	{
		$parts = [];
		foreach (self::normalizeSectionIds($sectionIds) as $sectionId) {
			$margins = self::getSectionSubtreeMargins($sectionId);
			if ($margins !== null) {
				$parts[] = '(BS.LEFT_MARGIN >= ' . (int) $margins['left']
					. ' AND BS.RIGHT_MARGIN <= ' . (int) $margins['right'] . ')';
			}
		}
		if ($parts === []) {
			return null;
		}
		if (count($parts) === 1) {
			return $parts[0];
		}
		return '(' . implode(' OR ', $parts) . ')';
	}

	/**
	 * Дата автопроработки пуста (ещё не отмечали полный цикл).
	 */
	private static function sqlAutoAtEmpty(string $utsAlias, string $autoAtCol): string
	{
		$col = $utsAlias . '.' . $autoAtCol;

		return '(' . $col . ' IS NULL OR ' . $col . ' = "0000-00-00 00:00:00")';
	}

	/**
	 * HTML-поле (DETAIL_TEXT / DESCRIPTION) выглядит пустым — как isElementDetailEmpty / isSectionDescriptionEmpty.
	 * Приближение strip_tags+trim в SQL (без REGEXP_REPLACE — совместимо с MySQL 5.7).
	 */
	private static function sqlHtmlFieldEmpty(string $expr): string
	{
		$plain = 'TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE('
			. 'COALESCE(' . $expr . ', ""),'
			. '"&nbsp;", ""),'
			. '"&#160;", ""),'
			. '"<br>", ""),'
			. '"<br/>", ""),'
			. '"<br />", ""),'
			. '"</p>", ""),'
			. '"<p>", ""),'
			. '"</div>", "")'
			. ')';

		return '(' . $expr . ' IS NULL OR TRIM(' . $expr . ') = "" OR CHAR_LENGTH(' . $plain . ') = 0)';
	}

	private static function sqlHtmlFieldFilled(string $expr): string
	{
		return 'NOT ' . self::sqlHtmlFieldEmpty($expr);
	}

	/**
	 * Фильтр ACTIVE для автопроработки.
	 * active_only=1 → только активные; active_only=0 → без фильтра.
	 * Иначе active=Y|N|'' (пусто = без фильтра). По умолчанию Y.
	 *
	 * @return 'Y'|'N'|''
	 */
	public static function activeParamFromRequest(array $params): string
	{
		if (array_key_exists('active_only', $params)) {
			$v = $params['active_only'];
			if ($v === true || $v === 1 || $v === '1' || $v === 'Y' || $v === 'y' || $v === 'true') {
				return 'Y';
			}
			return '';
		}
		$active = (string) ($params['active'] ?? 'Y');
		if ($active === 'Y' || $active === 'N') {
			return $active;
		}

		return '';
	}

	/** @param list<string> $where */
	private static function appendActiveWhere(array &$where, string $tableAlias, array $params): void
	{
		global $DB;
		$active = self::activeParamFromRequest($params);
		if ($active === 'Y' || $active === 'N') {
			$where[] = $tableAlias . ".ACTIVE = '" . $DB->ForSql($active) . "'";
		}
	}

	/**
	 * Товары с короткой фразой — кандидаты на автопроработку.
	 *
	 * @param array{page?:int,page_size?:int,q?:string,filter?:string,sort?:string,section_id?:int,section_ids?:int[]|string,active_only?:bool|int|string,active?:string} $params
	 *        filter: all|todo|todo_ready|todo_all|done|scored|skipped
	 *          todo = без AUTO_AT и без описания (нужна генерация)
	 *          todo_ready = без AUTO_AT, описание уже есть (ручная проработка / можно только отметить)
	 *          todo_all = без AUTO_AT (старое поведение «Ещё без автопроработки»)
	 *          skipped = UF_TITLO_AUTO_SKIP = 1 (исключены из автопроработки)
	 *        sort: id_desc|score_asc
	 *        section_ids: ветки каталога (раздел + подразделы); пусто = все
	 *        active_only: 1 = только ACTIVE=Y (по умолчанию); 0 = активные и неактивные
	 * @return array{items:array,total:int,page:int,page_size:int,pages:int,sort:string,section_id:int,section_ids:int[],active:string}
	 */
	public static function listElementsForAuto(array $params): array
	{
		global $DB;

		WorkHistory::ensureTables();
		UserFields::ensurePhraseField();

		$iblockId = Config::iblockId();
		$page = max(1, (int) ($params['page'] ?? 1));
		$pageSize = max(1, min(100, (int) ($params['page_size'] ?? 25)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo'); // all|todo|todo_ready|todo_all|done|scored|skipped
		$sort = (string) ($params['sort'] ?? 'id_desc');
		if ($sort !== 'score_asc') {
			$sort = 'id_desc';
		}
		$sectionIds = self::sectionIdsFromParams($params);
		$sectionId = $sectionIds[0] ?? 0;
		$activeParam = self::activeParamFromRequest($params);

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$phraseCol = UserFields::PHRASE_FIELD;
		$autoAtCol = UserFields::AUTO_AT_FIELD;
		$autoSkipCol = UserFields::AUTO_SKIP_FIELD;
		$autoEmpty = self::sqlAutoAtEmpty('UTS', $autoAtCol);
		$detailExpr = self::sqlCatalogTextExpr(Config::detailTextField(), 'BE');
		$detailEmpty = self::sqlHtmlFieldEmpty($detailExpr);
		$detailFilled = self::sqlHtmlFieldFilled($detailExpr);

		$where = [
			'BE.IBLOCK_ID = ' . (int) $iblockId,
			'(BE.WF_STATUS_ID IS NULL OR BE.WF_STATUS_ID = 1)',
			'(BE.WF_PARENT_ELEMENT_ID IS NULL OR BE.WF_PARENT_ELEMENT_ID = 0)',
			'(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")',
		];
		self::appendActiveWhere($where, 'BE', $params);

		$skipCond = self::sqlElementAutoSkipCondition($filterMode);
		if ($skipCond !== null) {
			$where[] = $skipCond;
		}

		if ($filterMode === 'todo') {
			$where[] = $autoEmpty;
			$where[] = $detailEmpty;
		} elseif ($filterMode === 'todo_ready') {
			$where[] = $autoEmpty;
			$where[] = $detailFilled;
		} elseif ($filterMode === 'todo_all') {
			$where[] = $autoEmpty;
		} elseif ($filterMode === 'done') {
			$where[] = '(UTS.' . $autoAtCol . ' IS NOT NULL AND UTS.' . $autoAtCol . ' <> "0000-00-00 00:00:00")';
		} elseif ($filterMode === 'scored') {
			$where[] = 'EXISTS (
				SELECT 1 FROM titlo_work_history whx
				WHERE whx.ENTITY_TYPE = \'E\' AND whx.ENTITY_ID = BE.ID
				  AND (whx.BEFORE_POINTS IS NOT NULL OR whx.AFTER_POINTS IS NOT NULL)
			)';
		} elseif ($filterMode === 'skipped') {
			// только флаг auto_skip — других условий нет
		}

		$branchSql = self::sqlElementInAnySectionSubtree('BE', $sectionIds, $iblockId);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		} else {
			$sectionIds = [];
			$sectionId = 0;
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BE', 'E', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		$whereSql = implode(' AND ', $where);
		$offset = ($page - 1) * $pageSize;

		$whJoin = "
			LEFT JOIN (
				SELECT wh.ENTITY_ID,
					wh.ID AS WH_ID,
					wh.BEFORE_POINTS, wh.AFTER_POINTS,
					wh.BEFORE_POINTS_IDEAL, wh.AFTER_POINTS_IDEAL,
					wh.BEFORE_HISTORY_ID, wh.AFTER_HISTORY_ID,
					wh.BEFORE_AT, wh.AFTER_AT
				FROM titlo_work_history wh
				INNER JOIN (
					SELECT ENTITY_ID, MAX(ID) AS mid
					FROM titlo_work_history
					WHERE ENTITY_TYPE = 'E'
					GROUP BY ENTITY_ID
				) last ON last.mid = wh.ID
			) WH ON WH.ENTITY_ID = BE.ID
		";

		$total = (int) ($DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
		")->Fetch()['CNT'] ?? 0);

		$orderSql = 'BE.ID DESC';
		if ($sort === 'score_asc') {
			$orderSql = '(COALESCE(WH.AFTER_POINTS, WH.BEFORE_POINTS) IS NULL) ASC,'
				. ' COALESCE(WH.AFTER_POINTS, WH.BEFORE_POINTS) ASC,'
				. ' BE.ID DESC';
		}
		if ($q !== '' && !ctype_digit($q)) {
			$orderSql = self::sqlSearchRelevanceScore('BE', $q, $phraseCol) . ' DESC, ' . $orderSql;
		}

		$res = $DB->Query("
			SELECT
				BE.ID,
				BE.NAME,
				BE.CODE,
				BE.ACTIVE,
				{$detailExpr} AS DETAIL_TEXT,
				CHAR_LENGTH(COALESCE({$detailExpr}, '')) AS DETAIL_LEN,
				UTS.{$phraseCol} AS TITLO_PHRASE,
				UTS.{$autoAtCol} AS TITLO_AUTO_AT,
				UTS.{$autoSkipCol} AS TITLO_AUTO_SKIP,
				WH.WH_ID,
				WH.BEFORE_POINTS, WH.AFTER_POINTS,
				WH.BEFORE_POINTS_IDEAL, WH.AFTER_POINTS_IDEAL,
				WH.BEFORE_HISTORY_ID, WH.AFTER_HISTORY_ID,
				WH.BEFORE_AT, WH.AFTER_AT
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			{$whJoin}
			WHERE {$whereSql}
			ORDER BY {$orderSql}
			LIMIT " . (int) $pageSize . ' OFFSET ' . (int) $offset . '
		');

		$items = [];
		while ($row = $res->Fetch()) {
			$detailRaw = (string) ($row['DETAIL_TEXT'] ?? '');
			$detailPlain = trim(html_entity_decode(strip_tags($detailRaw), ENT_QUOTES, 'UTF-8'));
			$autoAt = UserFields::formatPhraseAt($row['TITLO_AUTO_AT'] ?? null);
			$score = null;
			$whId = (int) ($row['WH_ID'] ?? 0);
			if ($whId > 0) {
				$afterHid = $row['AFTER_HISTORY_ID'] !== null && $row['AFTER_HISTORY_ID'] !== ''
					? (int) $row['AFTER_HISTORY_ID'] : 0;
				$useAfter = $afterHid > 0 && $row['AFTER_POINTS'] !== null && $row['AFTER_POINTS'] !== '';
				if ($useAfter) {
					$score = [
						'points' => (float) $row['AFTER_POINTS'],
						'points_ideal' => $row['AFTER_POINTS_IDEAL'] !== null && $row['AFTER_POINTS_IDEAL'] !== ''
							? (float) $row['AFTER_POINTS_IDEAL'] : null,
						'history_id' => $afterHid,
						'at' => (string) ($row['AFTER_AT'] ?? ''),
						'work_id' => $whId,
					];
				} else {
					$beforeHid = $row['BEFORE_HISTORY_ID'] !== null && $row['BEFORE_HISTORY_ID'] !== ''
						? (int) $row['BEFORE_HISTORY_ID'] : 0;
					$score = [
						'points' => $row['BEFORE_POINTS'] !== null && $row['BEFORE_POINTS'] !== ''
							? (float) $row['BEFORE_POINTS'] : null,
						'points_ideal' => $row['BEFORE_POINTS_IDEAL'] !== null && $row['BEFORE_POINTS_IDEAL'] !== ''
							? (float) $row['BEFORE_POINTS_IDEAL'] : null,
						'history_id' => $beforeHid > 0 ? $beforeHid : null,
						'at' => (string) ($row['BEFORE_AT'] ?? ''),
						'work_id' => $whId,
					];
					if ($score['points'] === null && $score['history_id'] === null) {
						$score = null;
					}
				}
			}
			$items[] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'code' => (string) $row['CODE'],
				'active' => (string) ($row['ACTIVE'] ?? 'Y') === 'Y',
				'titlo_phrase' => trim((string) ($row['TITLO_PHRASE'] ?? '')),
				'detail_chars' => mb_strlen($detailPlain),
				'has_detail' => $detailPlain !== '',
				'auto_at' => $autoAt,
				'auto_done' => $autoAt !== '',
				'auto_skip' => (int) ($row['TITLO_AUTO_SKIP'] ?? 0) === 1,
				'score' => $score,
				'url' => '',
			];
		}

		$urlMap = UrlBuilder::mapElementUrls(array_column($items, 'id'));
		$queueMap = BatchQueue::activeByEntityIds(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::product($item['code'], $id);
			$item['queue'] = $queueMap[$id] ?? null;
			$item['single_url'] = 'titlo_relevance_single.php?lang=' . LANGUAGE_ID . '&ENTITY=E&ID=' . $id;
		}
		unset($item);

		$pages = $pageSize > 0 ? (int) max(1, (int) ceil($total / $pageSize)) : 1;
		if ($total === 0) {
			$pages = 1;
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'pages' => $pages,
			'sort' => $sort,
			'section_id' => $sectionId,
			'section_ids' => $sectionIds,
			'active' => $activeParam,
		];
	}

	/**
	 * ID товаров по тем же фильтрам, что listElementsForAuto (для «выбрать все найденные»).
	 *
	 * @param array{q?:string,filter?:string,section_id?:int,section_ids?:int[]|string,limit?:int,active_only?:bool|int|string,active?:string} $params
	 * @return array{ids:int[],total:int,truncated:bool,limit:int}
	 */
	public static function listElementIdsForAuto(array $params): array
	{
		global $DB;

		UserFields::ensurePhraseField();
		$iblockId = Config::iblockId();
		$limit = max(1, min(2000, (int) ($params['limit'] ?? 2000)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$sectionIds = self::sectionIdsFromParams($params);

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_element';
		$phraseCol = UserFields::PHRASE_FIELD;
		$autoAtCol = UserFields::AUTO_AT_FIELD;
		$autoEmpty = self::sqlAutoAtEmpty('UTS', $autoAtCol);
		$detailExpr = self::sqlCatalogTextExpr(Config::detailTextField(), 'BE');
		$detailEmpty = self::sqlHtmlFieldEmpty($detailExpr);
		$detailFilled = self::sqlHtmlFieldFilled($detailExpr);

		$where = [
			'BE.IBLOCK_ID = ' . (int) $iblockId,
			'(BE.WF_STATUS_ID IS NULL OR BE.WF_STATUS_ID = 1)',
			'(BE.WF_PARENT_ELEMENT_ID IS NULL OR BE.WF_PARENT_ELEMENT_ID = 0)',
			'(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")',
		];
		self::appendActiveWhere($where, 'BE', $params);

		$skipCond = self::sqlElementAutoSkipCondition($filterMode);
		if ($skipCond !== null) {
			$where[] = $skipCond;
		}

		if ($filterMode === 'todo') {
			$where[] = $autoEmpty;
			$where[] = $detailEmpty;
		} elseif ($filterMode === 'todo_ready') {
			$where[] = $autoEmpty;
			$where[] = $detailFilled;
		} elseif ($filterMode === 'todo_all') {
			$where[] = $autoEmpty;
		} elseif ($filterMode === 'done') {
			$where[] = '(UTS.' . $autoAtCol . ' IS NOT NULL AND UTS.' . $autoAtCol . ' <> "0000-00-00 00:00:00")';
		} elseif ($filterMode === 'scored') {
			$where[] = 'EXISTS (
				SELECT 1 FROM titlo_work_history whx
				WHERE whx.ENTITY_TYPE = \'E\' AND whx.ENTITY_ID = BE.ID
				  AND (whx.BEFORE_POINTS IS NOT NULL OR whx.AFTER_POINTS IS NOT NULL)
			)';
		} elseif ($filterMode === 'skipped') {
			// только auto_skip
		}

		$branchSql = self::sqlElementInAnySectionSubtree('BE', $sectionIds, $iblockId);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BE', 'E', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		$whereSql = implode(' AND ', $where);

		$total = (int) ($DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
		")->Fetch()['CNT'] ?? 0);

		$res = $DB->Query("
			SELECT BE.ID
			FROM b_iblock_element BE
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BE.ID
			WHERE {$whereSql}
			ORDER BY BE.ID DESC
			LIMIT " . (int) $limit . '
		');

		$ids = [];
		while ($row = $res->Fetch()) {
			$id = (int) ($row['ID'] ?? 0);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return [
			'ids' => $ids,
			'total' => $total,
			'truncated' => $total > count($ids),
			'limit' => $limit,
		];
	}

	/**
	 * Пагинированный список категорий для автопроработки.
	 *
	 * @param array{page?:int,page_size?:int,q?:string,filter?:string,sort?:string,section_id?:int,section_ids?:int[]|string,active_only?:bool|int|string,active?:string} $params
	 *        filter: all|todo|todo_ready|todo_all|done|scored — как у listElementsForAuto
	 *        active_only: 1 = только ACTIVE=Y (по умолчанию); 0 = активные и неактивные
	 * @return array{items:array,total:int,page:int,page_size:int,pages:int,sort:string,section_id:int,section_ids:int[],active:string}
	 */
	public static function listSectionsForAuto(array $params): array
	{
		global $DB;

		WorkHistory::ensureTables();

		$iblockId = Config::iblockId();
		$page = max(1, (int) ($params['page'] ?? 1));
		$pageSize = max(1, min(100, (int) ($params['page_size'] ?? 25)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$sort = (string) ($params['sort'] ?? 'id_desc');
		if ($sort !== 'score_asc') {
			$sort = 'id_desc';
		}
		$sectionIds = self::sectionIdsFromParams($params);
		$sectionId = $sectionIds[0] ?? 0;
		$activeParam = self::activeParamFromRequest($params);

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$phraseCol = UserFields::PHRASE_FIELD;
		$autoAtCol = UserFields::AUTO_AT_FIELD;
		$autoEmpty = self::sqlAutoAtEmpty('UTS', $autoAtCol);
		$detailExpr = self::sqlCatalogTextExpr(Config::sectionTextField(), 'BS');
		$detailEmpty = self::sqlHtmlFieldEmpty($detailExpr);
		$detailFilled = self::sqlHtmlFieldFilled($detailExpr);

		$where = [
			'BS.IBLOCK_ID = ' . (int) $iblockId,
			'(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")',
		];
		self::appendActiveWhere($where, 'BS', $params);

		if ($filterMode === 'todo') {
			$where[] = $autoEmpty;
			$where[] = $detailEmpty;
		} elseif ($filterMode === 'todo_ready') {
			$where[] = $autoEmpty;
			$where[] = $detailFilled;
		} elseif ($filterMode === 'todo_all') {
			$where[] = $autoEmpty;
		} elseif ($filterMode === 'done') {
			$where[] = '(UTS.' . $autoAtCol . ' IS NOT NULL AND UTS.' . $autoAtCol . ' <> "0000-00-00 00:00:00")';
		} elseif ($filterMode === 'scored') {
			$where[] = 'EXISTS (
				SELECT 1 FROM titlo_work_history whx
				WHERE whx.ENTITY_TYPE = \'S\' AND whx.ENTITY_ID = BS.ID
				  AND (whx.BEFORE_POINTS IS NOT NULL OR whx.AFTER_POINTS IS NOT NULL)
			)';
		}
		$skipCond = self::sqlSectionAutoSkipCondition($filterMode);
		if ($skipCond !== null) {
			$where[] = $skipCond;
		}
		if ($filterMode === 'noindex') {
			$where[] = IndexingControl::sqlSectionNoindexExpr('BS', 'UTS');
		} elseif ($filterMode === 'skipped_open') {
			$where[] = 'NOT ' . IndexingControl::sqlSectionNoindexExpr('BS', 'UTS');
		}

		$dupSql = self::sqlSectionPhraseDupJoin($iblockId, $uts, $phraseCol);
		if ($filterMode === 'phrase_dup') {
			$where[] = 'PD.CNT IS NOT NULL';
		}

		$branchSql = self::sqlSectionInAnySubtree($sectionIds);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		} else {
			$sectionIds = [];
			$sectionId = 0;
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BS', 'S', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		$whereSql = implode(' AND ', $where);
		$offset = ($page - 1) * $pageSize;

		$whJoin = "
			LEFT JOIN (
				SELECT wh.ENTITY_ID,
					wh.ID AS WH_ID,
					wh.BEFORE_POINTS, wh.AFTER_POINTS,
					wh.BEFORE_POINTS_IDEAL, wh.AFTER_POINTS_IDEAL,
					wh.BEFORE_HISTORY_ID, wh.AFTER_HISTORY_ID,
					wh.BEFORE_AT, wh.AFTER_AT
				FROM titlo_work_history wh
				INNER JOIN (
					SELECT ENTITY_ID, MAX(ID) AS mid
					FROM titlo_work_history
					WHERE ENTITY_TYPE = 'S'
					GROUP BY ENTITY_ID
				) last ON last.mid = wh.ID
			) WH ON WH.ENTITY_ID = BS.ID
		";

		$total = (int) ($DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			{$dupSql}
			WHERE {$whereSql}
		")->Fetch()['CNT'] ?? 0);

		$orderSql = 'BS.ID DESC';
		if ($sort === 'score_asc') {
			$orderSql = '(COALESCE(WH.AFTER_POINTS, WH.BEFORE_POINTS) IS NULL) ASC,'
				. ' COALESCE(WH.AFTER_POINTS, WH.BEFORE_POINTS) ASC,'
				. ' BS.ID DESC';
		}
		// Одинаковая фраза у нескольких категорий — сверху, рядом друг с другом: сначала решить, кого прорабатывать.
		$orderSql = '(PD.CNT IS NULL) ASC, PD.P ASC, BS.DEPTH_LEVEL ASC, ' . $orderSql;
		if ($q !== '' && !ctype_digit($q)) {
			$orderSql = self::sqlSearchRelevanceScore('BS', $q, $phraseCol) . ' DESC, ' . $orderSql;
		}

		$res = $DB->Query("
			SELECT
				BS.ID,
				BS.NAME,
				BS.CODE,
				BS.ACTIVE,
				BS.IBLOCK_SECTION_ID,
				PSN.NAME AS PARENT_NAME,
				{$detailExpr} AS DESCRIPTION,
				CHAR_LENGTH(COALESCE({$detailExpr}, '')) AS DETAIL_LEN,
				UTS.{$phraseCol} AS TITLO_PHRASE,
				UTS.{$autoAtCol} AS TITLO_AUTO_AT,
				UTS." . UserFields::AUTO_SKIP_FIELD . " AS TITLO_AUTO_SKIP,
				PD.CNT AS PHRASE_DUP_CNT,
				WH.WH_ID,
				WH.BEFORE_POINTS, WH.AFTER_POINTS,
				WH.BEFORE_POINTS_IDEAL, WH.AFTER_POINTS_IDEAL,
				WH.BEFORE_HISTORY_ID, WH.AFTER_HISTORY_ID,
				WH.BEFORE_AT, WH.AFTER_AT
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			LEFT JOIN b_iblock_section PSN ON PSN.ID = BS.IBLOCK_SECTION_ID
			{$dupSql}
			{$whJoin}
			WHERE {$whereSql}
			ORDER BY {$orderSql}
			LIMIT " . (int) $pageSize . ' OFFSET ' . (int) $offset . '
		');

		$items = [];
		while ($row = $res->Fetch()) {
			$detailRaw = (string) ($row['DESCRIPTION'] ?? '');
			$detailPlain = trim(html_entity_decode(strip_tags($detailRaw), ENT_QUOTES, 'UTF-8'));
			$autoAt = UserFields::formatPhraseAt($row['TITLO_AUTO_AT'] ?? null);
			$score = null;
			$whId = (int) ($row['WH_ID'] ?? 0);
			if ($whId > 0) {
				$afterHid = $row['AFTER_HISTORY_ID'] !== null && $row['AFTER_HISTORY_ID'] !== ''
					? (int) $row['AFTER_HISTORY_ID'] : 0;
				$useAfter = $afterHid > 0 && $row['AFTER_POINTS'] !== null && $row['AFTER_POINTS'] !== '';
				if ($useAfter) {
					$score = [
						'points' => (float) $row['AFTER_POINTS'],
						'points_ideal' => $row['AFTER_POINTS_IDEAL'] !== null && $row['AFTER_POINTS_IDEAL'] !== ''
							? (float) $row['AFTER_POINTS_IDEAL'] : null,
						'history_id' => $afterHid,
						'at' => (string) ($row['AFTER_AT'] ?? ''),
						'work_id' => $whId,
					];
				} else {
					$beforeHid = $row['BEFORE_HISTORY_ID'] !== null && $row['BEFORE_HISTORY_ID'] !== ''
						? (int) $row['BEFORE_HISTORY_ID'] : 0;
					$score = [
						'points' => $row['BEFORE_POINTS'] !== null && $row['BEFORE_POINTS'] !== ''
							? (float) $row['BEFORE_POINTS'] : null,
						'points_ideal' => $row['BEFORE_POINTS_IDEAL'] !== null && $row['BEFORE_POINTS_IDEAL'] !== ''
							? (float) $row['BEFORE_POINTS_IDEAL'] : null,
						'history_id' => $beforeHid > 0 ? $beforeHid : null,
						'at' => (string) ($row['BEFORE_AT'] ?? ''),
						'work_id' => $whId,
					];
					if ($score['points'] === null && $score['history_id'] === null) {
						$score = null;
					}
				}
			}
			$items[] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'code' => (string) $row['CODE'],
				'active' => (string) ($row['ACTIVE'] ?? 'Y') === 'Y',
				'parent_id' => (int) ($row['IBLOCK_SECTION_ID'] ?? 0),
				'parent_name' => (string) ($row['PARENT_NAME'] ?? ''),
				'titlo_phrase' => trim((string) ($row['TITLO_PHRASE'] ?? '')),
				'detail_chars' => mb_strlen($detailPlain),
				'has_detail' => $detailPlain !== '',
				'auto_at' => $autoAt,
				'auto_done' => $autoAt !== '',
				'score' => $score,
				'url' => '',
				'auto_skip' => (int) ($row['TITLO_AUTO_SKIP'] ?? 0) === 1,
				'phrase_dup' => (int) ($row['PHRASE_DUP_CNT'] ?? 0) > 1 ? ['count' => (int) $row['PHRASE_DUP_CNT']] : null,
			];
		}

		self::attachSectionPhraseDupInfo($items, $iblockId, $uts, $phraseCol, $detailExpr);

		$urlMap = UrlBuilder::mapSectionUrls(array_column($items, 'id'));
		$queueMap = BatchQueue::activeByEntityIds(array_column($items, 'id'), 'S');
		$noindexMap = IndexingControl::mapSectionNoindex(array_column($items, 'id'));
		foreach ($items as &$item) {
			$id = $item['id'];
			$item['url'] = $urlMap[$id] ?? UrlBuilder::category($item['code'], $id);
			$item['queue'] = $queueMap[$id] ?? null;
			$item['noindex'] = !empty($noindexMap[$id]);
			$item['single_url'] = 'titlo_relevance_single.php?lang=' . LANGUAGE_ID . '&ENTITY=S&ID=' . $id;
		}
		unset($item);

		$pages = $pageSize > 0 ? (int) max(1, (int) ceil($total / $pageSize)) : 1;
		if ($total === 0) {
			$pages = 1;
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'pages' => $pages,
			'sort' => $sort,
			'section_id' => $sectionId,
			'section_ids' => $sectionIds,
			'active' => $activeParam,
		];
	}

	/**
	 * Почему в ветке нет категорий для автопроработки: разбивка активных разделов ветки.
	 *
	 * @param int[] $sectionIds
	 * @return array{total:int,no_phrase:int,with_detail:int,done:int,skipped:int}|null
	 */
	public static function sectionAutoBranchStats(array $sectionIds): ?array
	{
		global $DB;
		$branchSql = self::sqlSectionInAnySubtree(self::normalizeSectionIds($sectionIds));
		if ($branchSql === null) {
			return null;
		}
		$iblockId = (int) Config::iblockId();
		$uts = 'b_uts_iblock_' . $iblockId . '_section';
		$phraseCol = UserFields::PHRASE_FIELD;
		$autoAtCol = UserFields::AUTO_AT_FIELD;
		$skipCol = UserFields::AUTO_SKIP_FIELD;
		$detailFilled = self::sqlHtmlFieldFilled(self::sqlCatalogTextExpr(Config::sectionTextField(), 'BS'));
		$hasPhrase = "(UTS.{$phraseCol} IS NOT NULL AND UTS.{$phraseCol} <> '')";
		$row = $DB->Query("
			SELECT COUNT(*) AS TOTAL,
				SUM(CASE WHEN {$hasPhrase} THEN 0 ELSE 1 END) AS NO_PHRASE,
				SUM(CASE WHEN {$detailFilled} THEN 1 ELSE 0 END) AS WITH_DETAIL,
				SUM(CASE WHEN NOT " . self::sqlAutoAtEmpty('UTS', $autoAtCol) . " THEN 1 ELSE 0 END) AS DONE_CNT,
				SUM(CASE WHEN UTS.{$skipCol} = 1 THEN 1 ELSE 0 END) AS SKIPPED
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			WHERE BS.IBLOCK_ID = {$iblockId} AND BS.ACTIVE = 'Y' AND {$branchSql}
		")->Fetch() ?: [];
		return [
			'total' => (int) ($row['TOTAL'] ?? 0),
			'no_phrase' => (int) ($row['NO_PHRASE'] ?? 0),
			'with_detail' => (int) ($row['WITH_DETAIL'] ?? 0),
			'done' => (int) ($row['DONE_CNT'] ?? 0),
			'skipped' => (int) ($row['SKIPPED'] ?? 0),
		];
	}

	/**
	 * Флаг «не прорабатывать автоматически»: скрыт из рабочих фильтров, виден в «done»/«scored», отдельный фильтр «skipped».
	 */
	protected static function sqlSectionAutoSkipCondition(string $filterMode): ?string
	{
		$col = 'UTS.' . UserFields::AUTO_SKIP_FIELD;
		if ($filterMode === 'skipped' || $filterMode === 'skipped_open') {
			return $col . ' = 1';
		}
		if ($filterMode === 'done' || $filterMode === 'scored' || $filterMode === 'noindex') {
			return null;
		}
		return '(' . $col . ' IS NULL OR ' . $col . ' = 0)';
	}

	/**
	 * Товары с UF_TITLO_AUTO_SKIP: скрыты из рабочих фильтров автопроработки, отдельный фильтр «skipped».
	 */
	protected static function sqlElementAutoSkipCondition(string $filterMode): ?string
	{
		$col = 'UTS.' . UserFields::AUTO_SKIP_FIELD;
		if ($filterMode === 'skipped') {
			return $col . ' = 1';
		}
		if ($filterMode === 'done' || $filterMode === 'scored') {
			return null;
		}
		return '(' . $col . ' IS NULL OR ' . $col . ' = 0)';
	}

	/**
	 * JOIN PD: фраза, которая стоит у 2+ активных категорий (без учёта регистра и пробелов по краям).
	 */
	protected static function sqlSectionPhraseDupJoin(int $iblockId, string $uts, string $phraseCol): string
	{
		$skipCol = UserFields::AUTO_SKIP_FIELD;
		return "
			LEFT JOIN (
				SELECT LOWER(TRIM(U2.{$phraseCol})) AS P, COUNT(*) AS CNT
				FROM b_iblock_section S2
				INNER JOIN {$uts} U2 ON U2.VALUE_ID = S2.ID
				WHERE S2.IBLOCK_ID = " . (int) $iblockId . "
				  AND S2.ACTIVE = 'Y'
				  AND U2.{$phraseCol} IS NOT NULL AND TRIM(U2.{$phraseCol}) <> ''
				  AND (U2.{$skipCol} IS NULL OR U2.{$skipCol} = 0)
				GROUP BY LOWER(TRIM(U2.{$phraseCol}))
				HAVING COUNT(*) > 1
			) PD ON PD.P = LOWER(TRIM(UTS.{$phraseCol}))
		";
	}

	/**
	 * Для категорий с повторяющейся фразой: кто ещё с этой фразой и общий родитель (если есть).
	 *
	 * @param array<int, array> $items
	 */
	protected static function attachSectionPhraseDupInfo(array &$items, int $iblockId, string $uts, string $phraseCol, string $detailExpr): void
	{
		global $DB;
		$phrases = [];
		foreach ($items as $item) {
			if ($item['phrase_dup'] !== null) {
				$phrases[mb_strtolower(trim($item['titlo_phrase']))] = true;
			}
		}
		if ($phrases === []) {
			return;
		}
		$in = implode(',', array_map(static function ($p) use ($DB) {
			return "'" . $DB->ForSql($p) . "'";
		}, array_keys($phrases)));

		$members = [];
		$res = $DB->Query("
			SELECT BS.ID, BS.NAME, BS.IBLOCK_SECTION_ID, LOWER(TRIM(UTS.{$phraseCol})) AS P,
				PS.NAME AS PARENT_NAME,
				{$detailExpr} AS DESCRIPTION,
				UTS." . UserFields::AUTO_AT_FIELD . " AS AUTO_AT
			FROM b_iblock_section BS
			INNER JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			LEFT JOIN b_iblock_section PS ON PS.ID = BS.IBLOCK_SECTION_ID
			WHERE BS.IBLOCK_ID = " . (int) $iblockId . "
			  AND BS.ACTIVE = 'Y'
			  AND LOWER(TRIM(UTS.{$phraseCol})) IN ({$in})
			  AND (UTS." . UserFields::AUTO_SKIP_FIELD . " IS NULL OR UTS." . UserFields::AUTO_SKIP_FIELD . " = 0)
			ORDER BY BS.ID
		");
		while ($row = $res->Fetch()) {
			$plain = trim(html_entity_decode(strip_tags((string) ($row['DESCRIPTION'] ?? '')), ENT_QUOTES, 'UTF-8'));
			$members[(string) $row['P']][] = [
				'id' => (int) $row['ID'],
				'name' => (string) $row['NAME'],
				'parent_id' => (int) ($row['IBLOCK_SECTION_ID'] ?? 0),
				'parent_name' => (string) ($row['PARENT_NAME'] ?? ''),
				'detail_chars' => mb_strlen($plain),
				'auto_done' => UserFields::formatPhraseAt($row['AUTO_AT'] ?? null) !== '',
			];
		}

		$memberIds = [];
		foreach ($members as $list) {
			foreach ($list as $m) {
				$memberIds[] = $m['id'];
			}
		}
		$memberUrls = $memberIds !== [] ? UrlBuilder::mapSectionUrls($memberIds) : [];

		// Общий родитель группы: либо все с одной фразой — дети одного раздела,
		// либо у самого родителя та же фраза, а остальные — его дети.
		$groupParent = [];
		foreach ($members as $p => $list) {
			$pid = 0;
			$pids = array_values(array_unique(array_column($list, 'parent_id')));
			if (count($pids) === 1 && (int) $pids[0] > 0) {
				$pid = (int) $pids[0];
			} else {
				foreach ($list as $cand) {
					$allChildren = true;
					foreach ($list as $m) {
						if ($m['id'] !== $cand['id'] && $m['parent_id'] !== $cand['id']) {
							$allChildren = false;
							break;
						}
					}
					if ($allChildren) {
						$pid = $cand['id'];
						break;
					}
				}
			}
			$groupParent[$p] = $pid;
		}
		$parentIds = [];
		foreach ($groupParent as $pid) {
			if ($pid > 0) {
				$parentIds[$pid] = true;
			}
		}
		$parents = [];
		if ($parentIds !== []) {
			$res = $DB->Query("
				SELECT BS.ID, BS.NAME, BS.CODE, BS.ACTIVE,
					UTS.{$phraseCol} AS TITLO_PHRASE,
					{$detailExpr} AS DESCRIPTION
				FROM b_iblock_section BS
				LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
				WHERE BS.ID IN (" . implode(',', array_keys($parentIds)) . ")
			");
			$urlMap = UrlBuilder::mapSectionUrls(array_keys($parentIds));
			while ($row = $res->Fetch()) {
				$pid = (int) $row['ID'];
				$plain = trim(html_entity_decode(strip_tags((string) ($row['DESCRIPTION'] ?? '')), ENT_QUOTES, 'UTF-8'));
				$parents[$pid] = [
					'id' => $pid,
					'name' => (string) $row['NAME'],
					'active' => $row['ACTIVE'] === 'Y',
					'titlo_phrase' => trim((string) ($row['TITLO_PHRASE'] ?? '')),
					'has_detail' => $plain !== '',
					'detail_chars' => mb_strlen($plain),
					'url' => $urlMap[$pid] ?? UrlBuilder::category((string) $row['CODE'], $pid),
					'single_url' => 'titlo_relevance_single.php?lang=' . LANGUAGE_ID . '&ENTITY=S&ID=' . $pid,
				];
			}
		}

		foreach ($items as &$item) {
			if ($item['phrase_dup'] === null) {
				continue;
			}
			$p = mb_strtolower(trim($item['titlo_phrase']));
			$list = $members[$p] ?? [];
			$others = [];
			foreach ($list as $m) {
				if ($m['id'] !== $item['id']) {
					$others[] = [
						'id' => $m['id'],
						'name' => $m['name'],
						'parent_id' => $m['parent_id'],
						'parent_name' => $m['parent_name'],
						'detail_chars' => $m['detail_chars'],
						'auto_done' => $m['auto_done'],
						'single_url' => 'titlo_relevance_single.php?lang=' . LANGUAGE_ID . '&ENTITY=S&ID=' . $m['id'],
						'url' => $memberUrls[$m['id']] ?? '',
					];
				}
			}
			$pid = $groupParent[$p] ?? 0;
			$parent = $pid > 0 && isset($parents[$pid]) ? $parents[$pid] : null;
			if ($parent !== null) {
				$parent['same_phrase'] = mb_strtolower($parent['titlo_phrase']) === $p;
				$parent['is_self'] = $pid === $item['id'];
			}
			// Без общего родителя всё равно бывают связи внутри группы: раздел и его подраздел с одной фразой.
			$inGroup = array_fill_keys(array_column($list, 'id'), true);
			$childrenOf = [];
			foreach ($list as $m) {
				if (isset($inGroup[$m['parent_id']])) {
					$childrenOf[$m['parent_id']][] = $m['id'];
				}
			}
			$role = 'peer';
			if ($parent !== null) {
				$role = $parent['is_self'] ? 'parent' : 'child';
			} elseif (isset($inGroup[$item['parent_id']])) {
				$role = 'child';
			} elseif (!empty($childrenOf[$item['id']])) {
				$role = 'parent';
			}
			$item['phrase_dup'] = [
				'key' => $p,
				'count' => count($list),
				'member_ids' => array_column($list, 'id'),
				'self' => [
					'id' => $item['id'],
					'name' => $item['name'],
					'parent_id' => $item['parent_id'],
					'parent_name' => (string) ($item['parent_name'] ?? ''),
				],
				'others' => $others,
				'parent' => $parent,
				'role' => $role,
			];
		}
		unset($item);
	}

	/**
	 * ID категорий по тем же фильтрам, что listSectionsForAuto (для «выбрать все найденные»).
	 *
	 * @param array{q?:string,filter?:string,section_id?:int,section_ids?:int[]|string,limit?:int,active_only?:bool|int|string,active?:string} $params
	 * @return array{ids:int[],total:int,truncated:bool,limit:int}
	 */
	public static function listSectionIdsForAuto(array $params): array
	{
		global $DB;

		$iblockId = Config::iblockId();
		$limit = max(1, min(2000, (int) ($params['limit'] ?? 2000)));
		$q = trim((string) ($params['q'] ?? ''));
		$filterMode = (string) ($params['filter'] ?? 'todo');
		$sectionIds = self::sectionIdsFromParams($params);

		$uts = 'b_uts_iblock_' . (int) $iblockId . '_section';
		$phraseCol = UserFields::PHRASE_FIELD;
		$autoAtCol = UserFields::AUTO_AT_FIELD;
		$autoEmpty = self::sqlAutoAtEmpty('UTS', $autoAtCol);
		$detailExpr = self::sqlCatalogTextExpr(Config::sectionTextField(), 'BS');
		$detailEmpty = self::sqlHtmlFieldEmpty($detailExpr);
		$detailFilled = self::sqlHtmlFieldFilled($detailExpr);

		$where = [
			'BS.IBLOCK_ID = ' . (int) $iblockId,
			'(UTS.' . $phraseCol . ' IS NOT NULL AND UTS.' . $phraseCol . ' <> "")',
		];
		self::appendActiveWhere($where, 'BS', $params);

		if ($filterMode === 'todo') {
			$where[] = $autoEmpty;
			$where[] = $detailEmpty;
		} elseif ($filterMode === 'todo_ready') {
			$where[] = $autoEmpty;
			$where[] = $detailFilled;
		} elseif ($filterMode === 'todo_all') {
			$where[] = $autoEmpty;
		} elseif ($filterMode === 'done') {
			$where[] = '(UTS.' . $autoAtCol . ' IS NOT NULL AND UTS.' . $autoAtCol . ' <> "0000-00-00 00:00:00")';
		} elseif ($filterMode === 'scored') {
			$where[] = 'EXISTS (
				SELECT 1 FROM titlo_work_history whx
				WHERE whx.ENTITY_TYPE = \'S\' AND whx.ENTITY_ID = BS.ID
				  AND (whx.BEFORE_POINTS IS NOT NULL OR whx.AFTER_POINTS IS NOT NULL)
			)';
		}
		$skipCond = self::sqlSectionAutoSkipCondition($filterMode);
		if ($skipCond !== null) {
			$where[] = $skipCond;
		}
		if ($filterMode === 'noindex') {
			$where[] = IndexingControl::sqlSectionNoindexExpr('BS', 'UTS');
		} elseif ($filterMode === 'skipped_open') {
			$where[] = 'NOT ' . IndexingControl::sqlSectionNoindexExpr('BS', 'UTS');
		}

		$branchSql = self::sqlSectionInAnySubtree($sectionIds);
		if ($branchSql !== null) {
			$where[] = $branchSql;
		}

		if ($q !== '') {
			$cond = self::sqlPhraseSearchCondition($q, 'BS', 'S', $phraseCol);
			if ($cond !== '') {
				$where[] = $cond;
			}
		}

		$dupSql = '';
		if ($filterMode === 'phrase_dup') {
			$dupSql = self::sqlSectionPhraseDupJoin($iblockId, $uts, $phraseCol);
			$where[] = 'PD.CNT IS NOT NULL';
		}

		$whereSql = implode(' AND ', $where);

		$total = (int) ($DB->Query("
			SELECT COUNT(*) AS CNT
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			{$dupSql}
			WHERE {$whereSql}
		")->Fetch()['CNT'] ?? 0);

		$res = $DB->Query("
			SELECT BS.ID
			FROM b_iblock_section BS
			LEFT JOIN {$uts} UTS ON UTS.VALUE_ID = BS.ID
			{$dupSql}
			WHERE {$whereSql}
			ORDER BY BS.ID DESC
			LIMIT " . (int) $limit . '
		');

		$ids = [];
		while ($row = $res->Fetch()) {
			$id = (int) ($row['ID'] ?? 0);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return [
			'ids' => $ids,
			'total' => $total,
			'truncated' => $total > count($ids),
			'limit' => $limit,
		];
	}

	public static function isElementDetailEmpty(int $id): bool
	{
		if ($id <= 0) {
			return true;
		}
		$el = \CIBlockElement::GetList(
			[],
			['ID' => $id, 'IBLOCK_ID' => Config::iblockId()],
			false,
			false,
			['ID', 'PREVIEW_TEXT', 'DETAIL_TEXT']
		)->GetNext();
		if (!$el) {
			return true;
		}
		$raw = self::readCatalogFieldValue('E', $id, Config::detailTextField(), $el);

		return self::plainCatalogText($raw) === '';
	}

	public static function isSectionDescriptionEmpty(int $id): bool
	{
		if ($id <= 0) {
			return true;
		}
		$sec = \CIBlockSection::GetList(
			[],
			['ID' => $id, 'IBLOCK_ID' => Config::iblockId()],
			false,
			['ID', 'DESCRIPTION']
		)->GetNext();
		if (!$sec) {
			return true;
		}
		$raw = self::readCatalogFieldValue('S', $id, Config::sectionTextField(), $sec);

		return self::plainCatalogText($raw) === '';
	}

	public static function markElementAutoAt(int $id, ?string $mysqlDatetime = null): bool
	{
		if ($mysqlDatetime === null || $mysqlDatetime === '') {
			$mysqlDatetime = date('Y-m-d H:i:s');
		}
		return self::writeAutoAt('E', $id, $mysqlDatetime);
	}

	/** Сброс отметки автопроработки — товар снова «в работе». */
	public static function clearElementAutoAt(int $id): bool
	{
		return self::writeAutoAt('E', $id, null);
	}

	public static function markSectionAutoAt(int $id, ?string $mysqlDatetime = null): bool
	{
		if ($mysqlDatetime === null || $mysqlDatetime === '') {
			$mysqlDatetime = date('Y-m-d H:i:s');
		}
		return self::writeAutoAt('S', $id, $mysqlDatetime);
	}

	/** Сброс отметки автопроработки категории. */
	public static function clearSectionAutoAt(int $id): bool
	{
		return self::writeAutoAt('S', $id, null);
	}

	/**
	 * @param string $entityType E|S
	 * @param string|null $mysqlDatetime null = очистить колонку
	 */
	protected static function writeAutoAt(string $entityType, int $id, ?string $mysqlDatetime): bool
	{
		$entityType = strtoupper($entityType) === 'S' ? 'S' : 'E';
		if ($id <= 0) {
			return false;
		}
		$belongs = $entityType === 'S'
			? Config::sectionBelongsToCatalog($id)
			: Config::elementBelongsToCatalog($id);
		if (!$belongs) {
			return false;
		}
		global $DB;
		$iblockId = Config::iblockId();
		$col = UserFields::AUTO_AT_FIELD;
		$uts = 'b_uts_iblock_' . (int) $iblockId . ($entityType === 'S' ? '_section' : '_element');
		$clear = ($mysqlDatetime === null);
		$valSql = $clear ? 'NULL' : ("'" . $DB->ForSql($mysqlDatetime) . "'");
		$row = $DB->Query('SELECT VALUE_ID FROM ' . $uts . ' WHERE VALUE_ID = ' . (int) $id)->Fetch();
		if ($row) {
			$DB->Query('UPDATE ' . $uts . ' SET ' . $col . ' = ' . $valSql . ' WHERE VALUE_ID = ' . (int) $id);
		} elseif (!$clear) {
			$DB->Query(
				'INSERT INTO ' . $uts . ' (VALUE_ID, ' . $col . ') VALUES (' . (int) $id . ', ' . $valSql . ')'
			);
		}
		\CIBlock::clearIblockTagCache($iblockId);
		return true;
	}

	public static function saveSectionDescription(int $id, string $description): bool
	{
		if (!Config::sectionBelongsToCatalog($id)) {
			return false;
		}
		$ok = self::writeCatalogFieldValue('S', $id, Config::sectionTextField(), $description, true);
		if ($ok) {
			self::flushPublicPageCache($id, 'S');
		}
		return $ok;
	}

	/**
	 * SEO: в фрагменте описания (без page H1) — H3/H4 до первого H2 → H2;
	 * все H1 → H2; если H2 нет — все H3 (иначе H4) → H2.
	 */
	public static function normalizeHeadingHierarchy(string $html): string
	{
		if ($html === '' || !preg_match('#<h[1-6]\b#i', $html)) {
			return $html;
		}

		$promote34to2 = static function (string $chunk): string {
			$chunk = preg_replace('#<h([34])(\b[^>]*)>#i', '<h2$2>', $chunk) ?? $chunk;
			$chunk = preg_replace('#</h[34]>#i', '</h2>', $chunk) ?? $chunk;
			$chunk = preg_replace('#<h1(\b[^>]*)>#i', '<h2$1>', $chunk) ?? $chunk;
			$chunk = preg_replace('#</h1>#i', '</h2>', $chunk) ?? $chunk;

			return $chunk;
		};

		if (preg_match('#<h2\b#i', $html)) {
			// Сначала правим зону до первого уже существующего H2 (не после понижения H1)
			$parts = preg_split('#(?=<h2\b)#i', $html, 2);
			if (is_array($parts) && isset($parts[0], $parts[1])) {
				$html = $promote34to2($parts[0]) . $parts[1];
			}
		} elseif (preg_match('#<h3\b#i', $html)) {
			$html = preg_replace('#<h3(\b[^>]*)>#i', '<h2$1>', $html) ?? $html;
			$html = preg_replace('#</h3>#i', '</h2>', $html) ?? $html;
		} elseif (preg_match('#<h4\b#i', $html)) {
			$html = preg_replace('#<h4(\b[^>]*)>#i', '<h2$1>', $html) ?? $html;
			$html = preg_replace('#</h4>#i', '</h2>', $html) ?? $html;
		}

		// Оставшиеся H1 в тексте карточки
		$html = preg_replace('#<h1(\b[^>]*)>#i', '<h2$1>', $html) ?? $html;
		$html = preg_replace('#</h1>#i', '</h2>', $html) ?? $html;

		return $html;
	}

	/**
	 * Убрать ведущий Hn, если его текст совпадает с page H1 (vendors: «Оборудование компании X»).
	 * Затем normalizeHeadingHierarchy — чтобы H3 стали H2.
	 */
	public static function stripLeadingHeadingIfEquals(string $html, string $title): string
	{
		$html = (string) $html;
		$title = trim(preg_replace('/\s+/u', ' ', strip_tags($title)) ?? $title);
		if ($html === '' || $title === '') {
			return $html;
		}
		$titleNorm = function_exists('mb_strtolower')
			? mb_strtolower($title, 'UTF-8')
			: strtolower($title);

		$html2 = preg_replace_callback(
			'#^(\s*)<h([1-6])\b[^>]*>([\s\S]*?)</h\2>#iu',
			static function (array $m) use ($titleNorm): string {
				$txt = trim(preg_replace('/\s+/u', ' ', strip_tags($m[3])) ?? '');
				$txtNorm = function_exists('mb_strtolower')
					? mb_strtolower($txt, 'UTF-8')
					: strtolower($txt);
				if ($txtNorm === $titleNorm) {
					return $m[1];
				}

				return $m[0];
			},
			$html,
			1
		);

		if ($html2 !== null && $html2 !== $html) {
			$html = $html2;

			return self::normalizeHeadingHierarchy($html);
		}

		return $html;
	}

	/**
	 * Лёгкие W3C-фиксы разметки без DOM-allowlist (можно на news/vendors/reviews).
	 */
	public static function fixW3cMarkupGlitches(string $html): string
	{
		$html = (string) $html;
		if ($html === '') {
			return '';
		}
		// `src="…"; title=` / `height:auto"title=`
		$html = preg_replace('/(["\'])\s*;\s+(?=[a-zA-Z_][\w:-]*=)/', '$1 ', $html) ?? $html;
		$html = preg_replace('/(["\'])(?=[a-zA-Z_:][\w:-]*=)/', '$1 ', $html) ?? $html;
		// мусорные `p=""` на img/span
		$html = preg_replace('/\s+\bp\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
		// Word/кривой HTML: `6=""` / `margin-bottom:15px;=""` / `7px;"="` как атрибуты
		$html = preg_replace('/\s+\d+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/', '', $html) ?? $html;
		$html = preg_replace(
			'/\s+[^\s=<>]*\d+px;?[\"”\'\"]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/u',
			'',
			$html
		) ?? $html;
		$html = preg_replace(
			'/\s+(?:margin|padding)[^\s=<>]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i',
			'',
			$html
		) ?? $html;
		// `align` на figure (и прочих блоках) — убрать (в т.ч. первый атрибут)
		$html = preg_replace(
			'/<(figure|div|p|table|img)\b([^>]*?)\s+align\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)([^>]*)>/i',
			'<$1$2$3>',
			$html
		) ?? $html;
		// mso-* в style
		$html = preg_replace('/\s*mso-[a-z0-9-]+:[^;"]*;?/i', '', $html) ?? $html;
		// пустые <tr></tr>
		$html = preg_replace('#<tr\b[^>]*>\s*</tr>#i', '', $html) ?? $html;
		// двойной </p>
		$html = preg_replace('#(?:</p>\s*){2,}#i', '</p>', $html) ?? $html;
		// `#ссс` (кириллическая «с») → `#ccc`
		$html = preg_replace_callback('/#([сcСC]{3}|[сcСC]{6})\b/u', static function (array $m): string {
			$len = function_exists('mb_strlen') ? mb_strlen($m[1], 'UTF-8') : strlen($m[1]);
			return '#' . str_repeat('c', $len === 6 ? 6 : 3);
		}, $html) ?? $html;
		// `<a name="x"></a><hN>` → `<hN id="x">` (если id уже есть — только убрать якорь)
		$html = preg_replace_callback(
			'#<a\s+name\s*=\s*["\']?([^"\'>\s]+)["\']?\s*>\s*</a>\s*<(h[1-6])(\b[^>]*)>#i',
			static function (array $m): string {
				$tag = '<' . $m[2] . $m[3] . '>';
				if (preg_match('/\bid\s*=/i', $m[3])) {
					return $tag;
				}

				return '<' . $m[2] . $m[3] . ' id="' . htmlspecialchars($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">';
			},
			$html
		) ?? $html;
		$html = preg_replace('#<a\s+name\s*=\s*["\']?([^"\'>\s]+)["\']?\s*>\s*</a>#i', '', $html) ?? $html;
		// `<h3><div>…</div></h3>` → `<h3>…</h3>`
		$html = preg_replace(
			'#<(h[1-6])(\b[^>]*)>\s*<div\b[^>]*>([\s\S]*?)</div>\s*</\1>#i',
			'<$1$2>$3</$1>',
			$html
		) ?? $html;
		// heading внутри heading: `<h2>…<h2>` → закрыть первый
		$html = preg_replace(
			'#<(h[1-6])(\b[^>]*)>([^<]*?)\s*<(h[1-6])\b#i',
			'<$1$2>$3</$1><$4',
			$html
		) ?? $html;
		// `<h2>…<p>…</p></h2>` → `<h2>…</h2><p>…</p>`
		$html = preg_replace_callback(
			'#<(h[1-6])(\b[^>]*)>([\s\S]*?)</\1>#i',
			static function (array $m): string {
				if (!preg_match('#<p\b#i', $m[3])) {
					return $m[0];
				}
				$title = trim(preg_replace('#<p\b[^>]*>[\s\S]*$#i', '', $m[3]) ?? $m[3]);
				$rest = '';
				if (preg_match('#(<p\b[\s\S]*)$#i', $m[3], $mm)) {
					$rest = $mm[1];
				}
				$title = trim(strip_tags($title, '<br><strong><b><em><i><span><a>'));

				return ($title !== '' ? '<' . $m[1] . $m[2] . '>' . $title . '</' . $m[1] . '>' : '') . $rest;
			},
			$html
		) ?? $html;
		// двойной `<li><li>…</li></li>`
		$html = preg_replace('#<li(\b[^>]*)>\s*<li\b[^>]*>#i', '<li$1>', $html) ?? $html;
		$html = preg_replace('#</li>\s*</li>#i', '</li>', $html) ?? $html;
		// `<ol></li>` / `<ul></li>` — stray end tag
		$html = preg_replace('#<(ul|ol)(\b[^>]*)>\s*</li>#i', '<$1$2>', $html) ?? $html;
		// `<li>заголовок:</ol>` без </li>
		$html = preg_replace(
			'#<li(\b[^>]*)>([^<]*?):\s*</(ul|ol)>#iu',
			'<li$1>$2:</li></$3>',
			$html
		) ?? $html;
		// `<b><p>…</p></b>` → `<p>…</p>`
		$html = preg_replace(
			'#<(?:b|strong)>\s*<p\b[^>]*>([\s\S]*?)</p>\s*</(?:b|strong)>#i',
			'<p>$1</p>',
			$html
		) ?? $html;
		// `<span>…<b><p>` обёртки
		$html = preg_replace(
			'#<span\b[^>]*>\s*<p\b[^>]*>([\s\S]*?)</p>\s*</span>#i',
			'<p>$1</p>',
			$html
		) ?? $html;
		// лишний `</p>` подряд / после блочных
		$html = preg_replace('#(?:</p>\s*){2,}#i', '</p>', $html) ?? $html;
		$html = preg_replace('#</(div|td|th|li|ul|ol|h[1-6]|section|article)>\s*</p>#i', '</$1>', $html) ?? $html;
		// `<li><p>…</p></li>` → `<li>…</li>`
		$html = preg_replace(
			'#(<li\b[^>]*>)\s*<p\b[^>]*>([\s\S]*?)</p>\s*(</li>)#i',
			'$1$2$3',
			$html
		) ?? $html;
		// заголовок / br / p / текст прямо в ul|ol — разрезать список
		$html = self::fixListInnerBlocks($html);
		// пустые <li> и списки-заглушки; </li><ul> → вложить ul в предыдущий li
		$html = self::fixNestedListMarkup($html);
		// после вложенности снова убрать stray </li> сразу после открытия списка
		$html = preg_replace('#<(ul|ol)(\b[^>]*)>\s*</li>#i', '<$1$2>', $html) ?? $html;
		$html = self::dropOrphanListEndTags($html);
		// `<span>…<p>` / `<b><span><h2>` — block не в inline
		$html = preg_replace(
			'#<(?:b|strong)>\s*<span\b[^>]*>\s*(<h[1-6]\b[^>]*>[\s\S]*?</h[1-6]>)\s*</span>\s*</(?:b|strong)>#i',
			'$1',
			$html
		) ?? $html;
		$html = preg_replace(
			'#<span\b[^>]*>\s*(<h[1-6]\b[^>]*>[\s\S]*?</h[1-6]>)\s*</span>#i',
			'$1',
			$html
		) ?? $html;
		$html = preg_replace(
			'#<span\b[^>]*>\s*(?:<(?:b|strong)>\s*</(?:b|strong)>\s*)*(<p\b[^>]*>[\s\S]*?</p>)\s*</span>#i',
			'$1',
			$html
		) ?? $html;
		$html = preg_replace(
			'#<span\b[^>]*>\s*(<(?:ul|ol)\b[^>]*>[\s\S]*?</(?:ul|ol)>)\s*</span>#i',
			'$1',
			$html
		) ?? $html;
		// `<td>…<li>` без ul
		$html = preg_replace_callback(
			'#<(td|th|div)(\b[^>]*)>(\s*<li\b[\s\S]*?)</\1>#i',
			static function (array $m): string {
				if (preg_match('#<(?:ul|ol)\b#i', $m[3])) {
					return $m[0];
				}

				return '<' . $m[1] . $m[2] . '><ul>' . $m[3] . '</ul></' . $m[1] . '>';
			},
			$html
		) ?? $html;
		// голые `<li>` вне ul/ol → обернуть в <ul>
		$html = self::wrapOrphanListItems($html);
		// голый «< » (не тег) → &lt; — только в контентных полях
		$html = preg_replace('/<(?=\s)/', '&lt;', $html) ?? $html;

		return $html;
	}

	/**
	 * Удаляет </li></ul></ol></p> вне открытого контекста (стек).
	 */
	public static function dropOrphanListEndTags(string $html): string
	{
		if ($html === '' || !preg_match('#</(?:li|ul|ol|p|h[1-6])>#i', $html)) {
			return $html;
		}
		$parts = preg_split('#(</?(?:li|ul|ol|p|h[1-6])\b[^>]*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (!is_array($parts)) {
			return $html;
		}
		$out = '';
		$stack = [];
		foreach ($parts as $part) {
			if ($part === '' || $part === null) {
				continue;
			}
			if (preg_match('#^<(li|ul|ol|p|h[1-6])\b[^>]*>$#i', $part, $m)) {
				$stack[] = strtolower($m[1]);
				$out .= $part;
				continue;
			}
			if (preg_match('#^</(li|ul|ol|p|h[1-6])\s*>$#i', $part, $m)) {
				$tag = strtolower($m[1]);
				$idx = null;
				for ($i = count($stack) - 1; $i >= 0; $i--) {
					if ($stack[$i] === $tag) {
						$idx = $i;
						break;
					}
				}
				if ($idx === null) {
					// stray end tag — drop
					continue;
				}
				array_splice($stack, $idx, 1);
				$out .= $part;
				continue;
			}
			$out .= $part;
		}

		return $out;
	}

	/**
	 * W3C: внутри ul/ol нельзя hN/br/p/голый текст/соседний ul|ol без li —
	 * разрезать список или обернуть.
	 */
	public static function fixListInnerBlocks(string $html): string
	{
		if ($html === '' || !preg_match('#<(?:ul|ol)\b#i', $html)) {
			return $html;
		}
		foreach (['ul', 'ol'] as $list) {
			$html = preg_replace_callback(
				'#<' . $list . '(\b[^>]*)>([\s\S]*?)</' . $list . '>#i',
				static function (array $m) use ($list): string {
					$inner = $m[2];
					// Плохо: hN/br/p/голый текст; соседний ul|ol после </li>; ul|ol сразу в корне списка.
					// Нормально: <li>…<ul>…</ul></li> — не трогаем.
					$hasBadBlock = preg_match('#<(?:h[1-6]|br|p)\b#i', $inner)
						|| preg_match('#</li>\s*<(?:ul|ol)\b#i', $inner)
						|| preg_match('#<(?:ul|ol)\b[^>]*>\s*<(?:ul|ol)\b#i', $inner);
					$trimmed = trim($inner);
					$hasLeadingJunk = $trimmed !== ''
						&& !preg_match('#^<li\b#i', $trimmed)
						&& preg_match('#^[^<\s]#u', $trimmed);
					if (!$hasBadBlock && !$hasLeadingJunk) {
						return $m[0];
					}
					// убрать <br> между пунктами
					$inner = preg_replace('#</li>\s*<br\s*/?>#i', '</li>', $inner) ?? $inner;
					$inner = preg_replace('#<br\s*/?>\s*(?=<li\b)#i', '', $inner) ?? $inner;
					$inner = preg_replace('#<br\s*/?>#i', '', $inner) ?? $inner;
					// вынести только hN / p (вложенные ul|ol внутри li не трогаем)
					$parts = preg_split(
						'#(<(?:h[1-6]|p)\b[^>]*>[\s\S]*?</(?:h[1-6]|p)>)#i',
						$inner,
						-1,
						PREG_SPLIT_DELIM_CAPTURE
					);
					if (!is_array($parts)) {
						return '<' . $list . $m[1] . '>' . $inner . '</' . $list . '>';
					}
					$out = '';
					$buf = '';
					$flush = static function () use (&$buf, &$out, $list, $m): void {
						$buf = trim($buf);
						if ($buf === '') {
							return;
						}
						// только li?
						if (preg_match('#<li\b#i', $buf)) {
							$out .= '<' . $list . $m[1] . '>' . $buf . '</' . $list . '>';
						} else {
							$text = trim(strip_tags($buf));
							if ($text !== '') {
								$out .= '<' . $list . $m[1] . '><li>' . $buf . '</li></' . $list . '>';
							}
						}
						$buf = '';
					};
					foreach ($parts as $part) {
						if ($part === '' || $part === null) {
							continue;
						}
						if (preg_match('#^<(?:h[1-6]|p)\b#i', $part)) {
							$flush();
							$out .= $part;
							continue;
						}
						if (preg_match('#^<(?:ul|ol)\b#i', $part)) {
							$flush();
							// соседний список → в li
							$out .= '<' . $list . $m[1] . '><li>' . $part . '</li></' . $list . '>';
							continue;
						}
						$buf .= $part;
					}
					$flush();

					return $out !== '' ? $out : $m[0];
				},
				$html
			) ?? $html;
		}

		return $html;
	}

	/**
	 * Последовательности <li>…</li> вне существующих <ul>/<ol> → <ul>…</ul>.
	 */
	public static function wrapOrphanListItems(string $html): string
	{
		if ($html === '' || !preg_match('#<li\b#i', $html)) {
			return $html;
		}
		$parts = preg_split('#(<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (!is_array($parts)) {
			return $html;
		}
		$out = '';
		foreach ($parts as $part) {
			if ($part === '' || $part === null) {
				continue;
			}
			if (preg_match('#^<(?:ul|ol)\b#i', $part)) {
				$out .= $part;
				continue;
			}
			$out .= preg_replace(
				'#((?:(?:\s|<br\s*/?>)*<li\b[^>]*>[\s\S]*?</li>)+)#i',
				'<ul>$1</ul>',
				$part
			) ?? $part;
		}

		return $out;
	}

	/**
	 * W3C: ul/ol не могут быть прямым ребёнком ul/ol — только внутри li.
	 * Убирает пустые li/списки-заглушки и вкладывает «</li><ul>» в предыдущий li.
	 */
	public static function fixNestedListMarkup(string $html): string
	{
		if ($html === '' || !preg_match('#<(?:ul|ol)\b#i', $html)) {
			return $html;
		}
		for ($i = 0; $i < 4; $i++) {
			$prev = $html;
			$html = preg_replace('#<li\b[^>]*>\s*</li>#i', '', $html) ?? $html;
			$html = preg_replace(
				'#<(?:ul|ol)\b[^>]*>\s*(?:<li\b[^>]*>\s*</li>\s*)*</(?:ul|ol)>#i',
				'',
				$html
			) ?? $html;
			if ($html === $prev) {
				break;
			}
		}
		// </li><ul>…</ul> → <ul>…</ul></li> (вложить в предыдущий пункт)
		$html = preg_replace(
			'#</li>\s*(<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)#is',
			'$1</li>',
			$html
		) ?? $html;
		// <ol><ul> / <ul><ol> без li — обернуть вложенный список в li
		$html = preg_replace(
			'#(<(?:ul|ol)\b[^>]*>)\s*(<(?:ul|ol)\b)#i',
			'$1<li>$2',
			$html
		) ?? $html;
		// закрыть автоматически добавленный li перед концом родителя, если открыли выше
		// (простой случай: <li><ul>…</ul></ol> без </li>)
		$html = preg_replace(
			'#(<(?:ul|ol)\b[^>]*>\s*<li>\s*<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)\s*(</(?:ul|ol)>)#is',
			'$1</li>$2',
			$html
		) ?? $html;

		return $html;
	}

	/**
	 * Allowlist HTML перед записью в каталог (DETAIL_TEXT / DESCRIPTION).
	 * Теги/атрибуты под .vmd-desc; href только http(s)/mailto/#.
	 */
	public static function sanitizeCatalogHtml(string $html): string
	{
		$html = (string) $html;
		if (trim($html) === '') {
			return '';
		}

		// W3C: «error parsing attribute name» — `src="…"; title="…"` (лишняя `;` между атрибутами)
		$html = self::fixW3cMarkupGlitches($html);
		// `</br>` → `<br>` (иначе Unexpected end tag : br)
		$html = preg_replace('#</br\s*>#i', '<br>', $html) ?? $html;
		// `<h2Title</h2>` без `>` после имени тега
		$html = preg_replace('#<h([1-6])([^>\s/][^<]*)</h\1>#u', '<h$1>$2</h$1>', $html) ?? $html;
		// лишний `</p>` сразу после списка
		$html = preg_replace('#</ul>\s*</p>#i', '</ul>', $html) ?? $html;
		$html = preg_replace('#</ol>\s*</p>#i', '</ol>', $html) ?? $html;
		// «Заголовок</p><ul>» без открывающего <p>
		$html = preg_replace('#(^|[\n>])([А-ЯA-Z][^<\n]{1,80})</p>(\s*<ul)#u', '$1<p>$2</p>$3', $html) ?? $html;
		// typo text.м</ul>
		$html = preg_replace('#([^>])\.м</ul>#u', '$1.</li></ul>', $html) ?? $html;
		// SEO: иерархия заголовков в DETAIL_TEXT (H1→H2, H3/H4 до первого H2 → H2)
		$html = self::normalizeHeadingHierarchy($html);
		// background-color:none → transparent
		$html = preg_replace('/background-color\s*:\s*none\b/i', 'background-color:transparent', $html) ?? $html;
		// <img> без alt
		$html = preg_replace('/<img(?![^>]*\balt\s*=)(\s[^>]*)>/i', '<img alt=""$1>', $html) ?? $html;
		// голый «< » (не тег) → &lt;
		$html = preg_replace('/<(?=\s)/', '&lt;', $html) ?? $html;
		// <h2>…<ul>…</h2>
		$html = preg_replace_callback(
			'#<(h[1-6])(\b[^>]*)>([\s\S]*?)</\1>#i',
			static function (array $m): string {
				$inner = $m[3];
				if (!preg_match('#<(?:ul|ol)\b#i', $inner)) {
					return $m[0];
				}
				$parts = preg_split('#(<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)#is', $inner, -1, PREG_SPLIT_DELIM_CAPTURE);
				$title = '';
				$lists = '';
				foreach ($parts as $part) {
					if ($part === '' || $part === null) {
						continue;
					}
					if (preg_match('#^<(?:ul|ol)\b#i', $part)) {
						$lists .= $part;
					} else {
						$title .= $part;
					}
				}
				$title = trim($title);
				$out = $title !== '' ? '<' . $m[1] . $m[2] . '>' . $title . '</' . $m[1] . '>' : '';

				return $out . $lists;
			},
			$html
		) ?? $html;
		// <ul>/<ol> с <p> или голым текстом
		foreach (['ul', 'ol'] as $list) {
			$html = preg_replace_callback(
				'#<' . $list . '(\b[^>]*)>([\s\S]*?)</' . $list . '>#i',
				static function (array $m) use ($list): string {
					$inner = $m[2];
					$changed = false;
					// <li><p>…</p></li> → <li>…</li>
					$inner2 = preg_replace(
						'#(<li\b[^>]*>)\s*<p\b[^>]*>([\s\S]*?)</p>\s*(</li>)#i',
						'$1$2$3',
						$inner
					);
					if ($inner2 !== null && $inner2 !== $inner) {
						$inner = $inner2;
						$changed = true;
					}
					if (preg_match('#<p\b#i', $inner)) {
						$inner = preg_replace('#<p\b[^>]*>([\s\S]*?)</p>#i', '<li>$1</li>', $inner) ?? $inner;
						$changed = true;
					}
					$inner2 = preg_replace_callback(
						'#(^|</li>)\s*([^<\s][^<]*?)(?=<li>|</' . $list . '>|<(?:ul|ol)\b)#iu',
						static function (array $mm): string {
							$text = trim($mm[2]);
							if ($text === '') {
								return $mm[0];
							}

							return $mm[1] . '<li>' . $text . '</li>';
						},
						$inner
					);
					if ($inner2 !== null && $inner2 !== $inner) {
						$inner = $inner2;
						$changed = true;
					}

					return $changed ? '<' . $list . $m[1] . '>' . $inner . '</' . $list . '>' : $m[0];
				},
				$html
			) ?? $html;
		}
		// <div>…<li>… без ul — обернуть
		$html = preg_replace_callback(
			'#<div(\b[^>]*)>(\s*<li\b[\s\S]*?)</div>#i',
			static function (array $m): string {
				if (preg_match('#<(?:ul|ol)\b#i', $m[2])) {
					return $m[0];
				}

				return '<div' . $m[1] . '><ul>' . $m[2] . '</ul></div>';
			},
			$html
		) ?? $html;
		// <li>заголовок:</li><ul>…</ul> → <li>заголовок:<ul>…</ul></li>
		$html = preg_replace(
			'#<li>([^<]*)</li>\s*(<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)#is',
			'<li>$1$2</li>',
			$html
		) ?? $html;
		// <p>…<ol>/<ul>…</p> — списки нельзя внутри <p> (браузер закрывает p → orphan </p>)
		$html = preg_replace_callback(
			'#<p(\b[^>]*)>([\s\S]*?)</p>#i',
			static function (array $m): string {
				$attrs = $m[1];
				$inner = $m[2];
				if (!preg_match('#<(?:ul|ol)\b#i', $inner)) {
					return $m[0];
				}
				$parts = preg_split('#(<(?:ul|ol)\b[^>]*>.*?</(?:ul|ol)>)#is', $inner, -1, PREG_SPLIT_DELIM_CAPTURE);
				$out = '';
				foreach ($parts as $part) {
					if ($part === '' || $part === null) {
						continue;
					}
					if (preg_match('#^<(?:ul|ol)\b#i', $part)) {
						$out .= $part;
						continue;
					}
					$trim = preg_replace('#(?:\s*<br\s*/?>\s*)+#i', "\n", $part) ?? $part;
					if (trim(strip_tags($trim, '<img><a><strong><b><em><i><span><br>')) === '') {
						continue;
					}
					$out .= '<p' . $attrs . '>' . $part . '</p>';
				}
				return $out;
			},
			$html
		) ?? $html;
		// `<ul></li>текст` — </li> вместо <li>
		$html = preg_replace_callback('#<ul>(.*?)</ul>#is', static function (array $m): string {
			$inner = $m[1];
			if (!preg_match('#^\s*</li>#u', $inner)) {
				return $m[0];
			}
			$inner = preg_replace_callback(
				'#</li>([^<]+?)(?=</li>|<li>|</ul>|$)#us',
				static function (array $mm): string {
					$text = rtrim($mm[1]);
					return $text === '' ? '' : '<li>' . $text . '</li>';
				},
				$inner
			) ?? $inner;
			$inner = preg_replace('#</li>\s*</li>#u', '</li>', $inner) ?? $inner;
			return '<ul>' . $inner . '</ul>';
		}, $html) ?? $html;
		$html = preg_replace_callback('#<ol>(.*?)</ol>#is', static function (array $m): string {
			$inner = $m[1];
			if (!preg_match('#^\s*</li>#u', $inner)) {
				return $m[0];
			}
			$inner = preg_replace_callback(
				'#</li>([^<]+?)(?=</li>|<li>|</ol>|$)#us',
				static function (array $mm): string {
					$text = rtrim($mm[1]);
					return $text === '' ? '' : '<li>' . $text . '</li>';
				},
				$inner
			) ?? $inner;
			$inner = preg_replace('#</li>\s*</li>#u', '</li>', $inner) ?? $inner;
			return '<ol>' . $inner . '</ol>';
		}, $html) ?? $html;

		// Lucide-иконки: <div class="ic"><circle/…> без <svg> → W3C «Tag circle invalid»
		$html = preg_replace_callback(
			'#(<div\b[^>]*\bclass="[^"]*\bic\b[^"]*"[^>]*>)(.*?)(</div>)#is',
			static function (array $m): string {
				$inner = $m[2];
				if (stripos($inner, '<svg') !== false) {
					return $m[0];
				}
				if (!preg_match('#<(?:circle|rect|path|line|polyline|polygon|g)\b#i', $inner)) {
					return $m[0];
				}

				return $m[1]
					. '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
					. $inner
					. '</svg>'
					. $m[3];
			},
			$html
		) ?? $html;

		// FAQ: голый <summary> + .vmd-faq__a → <details> (не трогать уже обёрнутые)
		$html = preg_replace_callback(
			'#(.{0,24})<summary>(.*?)</summary>\s*(<div\b[^>]*\bclass="[^"]*\bvmd-faq__a\b[^"]*"[^>]*>.*?</div>)#is',
			static function (array $m): string {
				if (preg_match('/<details\b[^>]*>\s*$/i', $m[1])) {
					return $m[0];
				}

				return $m[1] . '<details><summary>' . $m[2] . '</summary>' . $m[3] . '</details>';
			},
			$html
		) ?? $html;
		// Снять двойную обёртку от прошлых прогонов
		$html = preg_replace('#<details(\s[^>]*)?>\s*<details(\s[^>]*)?>#i', '<details>', $html) ?? $html;
		$html = preg_replace('#</details>\s*</details>#i', '</details>', $html) ?? $html;

		// Старые HTML4-чекеры ругаются на <mark>
		$html = preg_replace('#<mark\b([^>]*)>#i', '<span class="vmd-mark"$1>', $html) ?? $html;
		$html = preg_replace('#</mark>#i', '</span>', $html) ?? $html;

		$allowedTags = [
			'article' => true, 'section' => true, 'header' => true, 'footer' => true,
			'div' => true, 'span' => true, 'p' => true, 'br' => true, 'hr' => true,
			'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true,
			'ul' => true, 'ol' => true, 'li' => true, 'dl' => true, 'dt' => true, 'dd' => true,
			'a' => true, 'strong' => true, 'b' => true, 'em' => true, 'i' => true, 'u' => true,
			's' => true, 'small' => true, 'sub' => true, 'sup' => true, 'mark' => true,
			'blockquote' => true, 'pre' => true, 'code' => true,
			'table' => true, 'thead' => true, 'tbody' => true, 'tfoot' => true,
			'tr' => true, 'th' => true, 'td' => true, 'caption' => true,
			'figure' => true, 'figcaption' => true, 'img' => true,
			// FAQ-аккордеон .vmd-faq (нативный <details>)
			'details' => true, 'summary' => true,
			// Lucide-иконки в .ic
			'svg' => true, 'path' => true, 'circle' => true, 'line' => true,
			'polyline' => true, 'polygon' => true, 'rect' => true, 'g' => true,
			'defs' => true, 'title' => true, 'desc' => true, 'use' => true,
			'clippath' => true, 'lineargradient' => true, 'stop' => true,
		];
		$allowedAttrs = [
			'class' => true, 'title' => true, 'lang' => true,
			'href' => true, 'target' => true, 'rel' => true,
			'src' => true, 'alt' => true, 'width' => true, 'height' => true,
			'colspan' => true, 'rowspan' => true, 'scope' => true,
			'open' => true,
			// SVG
			'viewbox' => true, 'fill' => true, 'stroke' => true,
			'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true,
			'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true,
			'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true,
			'points' => true, 'transform' => true, 'xmlns' => true, 'xmlns:xlink' => true,
			'aria-hidden' => true, 'role' => true, 'focusable' => true,
		];

		$wrapped = '<?xml encoding="UTF-8"><div id="titlo-sanitize-root">' . $html . '</div>';
		$prev = libxml_use_internal_errors(true);
		$dom = new \DOMDocument('1.0', 'UTF-8');
		$loaded = @$dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (!$loaded) {
			return strip_tags($html, '<' . implode('><', array_keys($allowedTags)) . '>');
		}

		$root = $dom->getElementById('titlo-sanitize-root');
		if (!$root) {
			return '';
		}

		self::sanitizeDomNode($root, $allowedTags, $allowedAttrs);

		$out = '';
		foreach ($root->childNodes as $child) {
			$out .= $dom->saveHTML($child);
		}

		return $out;
	}

	/**
	 * @param array<string,bool> $allowedTags
	 * @param array<string,bool> $allowedAttrs
	 */
	protected static function sanitizeDomNode(\DOMNode $node, array $allowedTags, array $allowedAttrs): void
	{
		if (!($node instanceof \DOMElement) && !($node instanceof \DOMDocument)) {
			return;
		}

		$toRemove = [];
		foreach (iterator_to_array($node->childNodes) as $child) {
			if ($child instanceof \DOMText || $child instanceof \DOMCdataSection) {
				continue;
			}
			if ($child instanceof \DOMComment) {
				$toRemove[] = $child;
				continue;
			}
			if (!($child instanceof \DOMElement)) {
				$toRemove[] = $child;
				continue;
			}

			$tag = strtolower($child->tagName);
			// DOM может отдавать clipPath как clippath — нормализуем ключ allowlist
			if ($tag === 'clippath') {
				$tag = 'clippath';
			}
			if (!isset($allowedTags[$tag])) {
				// unwrap: keep children, drop forbidden wrapper
				while ($child->firstChild) {
					$node->insertBefore($child->firstChild, $child);
				}
				$toRemove[] = $child;
				continue;
			}

			// SVG-примитивы только внутри <svg> — иначе W3C: Tag circle/rect/… invalid
			// (обёртка .ic → <svg> делается в sanitizeCatalogHtml до DOM)
			static $svgOnly = [
				'path' => true, 'circle' => true, 'line' => true, 'polyline' => true,
				'polygon' => true, 'rect' => true, 'g' => true, 'defs' => true,
				'use' => true, 'clippath' => true, 'lineargradient' => true, 'stop' => true,
			];
			if (isset($svgOnly[$tag])) {
				$inSvg = false;
				$walk = $child->parentNode;
				while ($walk instanceof \DOMElement) {
					if (strtolower($walk->tagName) === 'svg') {
						$inSvg = true;
						break;
					}
					$walk = $walk->parentNode;
				}
				if (!$inSvg) {
					// Последний шанс: обернуть одиночный примитив в svg
					$svg = $child->ownerDocument->createElement('svg');
					$svg->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
					$svg->setAttribute('viewBox', '0 0 24 24');
					$svg->setAttribute('fill', 'none');
					$svg->setAttribute('stroke', 'currentColor');
					$svg->setAttribute('stroke-width', '2');
					$svg->setAttribute('aria-hidden', 'true');
					$node->insertBefore($svg, $child);
					$svg->appendChild($child);
					self::sanitizeDomNode($svg, $allowedTags, $allowedAttrs);
					continue;
				}
			}

			$attrs = [];
			if ($child->hasAttributes()) {
				foreach (iterator_to_array($child->attributes) as $attr) {
					$attrs[] = $attr;
				}
			}
			foreach ($attrs as $attr) {
				$name = strtolower($attr->name);
				$val = (string) $attr->value;
				if (strpos($name, 'on') === 0 || !isset($allowedAttrs[$name])) {
					$child->removeAttribute($attr->name);
					continue;
				}
				if ($name === 'href' || $name === 'src') {
					$safe = self::sanitizeUrlAttr($val, $name === 'src');
					if ($safe === null) {
						$child->removeAttribute($attr->name);
					} else {
						$child->setAttribute($attr->name, $safe);
					}
					continue;
				}
				if ($name === 'target') {
					if ($val !== '_blank' && $val !== '_self') {
						$child->removeAttribute($attr->name);
					} else {
						$child->setAttribute('rel', 'noopener noreferrer');
					}
				}
			}

			self::sanitizeDomNode($child, $allowedTags, $allowedAttrs);
		}

		foreach ($toRemove as $dead) {
			if ($dead->parentNode) {
				$dead->parentNode->removeChild($dead);
			}
		}
	}

	protected static function sanitizeUrlAttr(string $url, bool $imgSrc): ?string
	{
		$url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($url === '' || $url[0] === '#') {
			return $url === '' ? null : $url;
		}
		// protocol-relative //evil.com — запрет
		if (strpos($url, '//') === 0) {
			return null;
		}
		if (preg_match('#^(mailto|tel):#i', $url)) {
			return $url;
		}
		if ($imgSrc && preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $url)) {
			return $url;
		}
		if (preg_match('#^https?://#i', $url) || preg_match('#^/[^/]#', $url) || $url === '/') {
			if (preg_match('#^\s*javascript\s*:#i', $url) || preg_match('#^\s*data\s*:#i', $url)) {
				return null;
			}
			return $url;
		}

		return null;
	}

	/**
	 * Preferred phrase for relevance: UF short name, else truncated NAME.
	 */
	public static function preferredPhrase(array $entity): string
	{
		$phrase = trim((string) ($entity['titlo_phrase'] ?? ''));
		if ($phrase !== '') {
			return mb_strlen($phrase) > 50 ? rtrim(mb_substr($phrase, 0, 50)) : $phrase;
		}
		$name = trim((string) ($entity['name'] ?? ''));
		if (mb_strlen($name) > 50) {
			return rtrim(mb_substr($name, 0, 50));
		}
		return $name;
	}
}
