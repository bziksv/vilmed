<?php

namespace Titlo\Relevance;

use Bitrix\Main\Loader;

class UserFields
{
	public const PHRASE_FIELD = 'UF_TITLO_PHRASE';
	public const SKIP_FIELD = 'UF_TITLO_PHRASE_SKIP';
	public const PHRASE_AT_FIELD = 'UF_TITLO_PHRASE_AT';
	/** Оригинальное NAME до замены короткой фразой. */
	public const NAME_ORIG_FIELD = 'UF_TITLO_NAME_ORIG';
	/** Дата автопроработки карточки (анализ → генерация → сохранение). */
	public const AUTO_AT_FIELD = 'UF_TITLO_AUTO_AT';
	/** Категория исключена из автопроработки (например, «Аппараты ИВЛ, Китай» — прорабатываем родителя). */
	public const AUTO_SKIP_FIELD = 'UF_TITLO_AUTO_SKIP';
	/** Макс. длина фразы (совпадает с лимитом NAME в Bitrix). Стандартные промпты ≈50, свой — до этого потолка. */
	public const PHRASE_MAX_LEN = 255;

	/**
	 * Ensure UF fields for Titlo name-check on catalog elements.
	 */
	public static function ensurePhraseField(int $iblockId = 0): bool
	{
		if (!Loader::includeModule('iblock')) {
			return false;
		}

		$iblockId = $iblockId > 0 ? $iblockId : Config::iblockId();
		if ($iblockId <= 0) {
			return false;
		}

		$okElement = self::ensurePhraseFieldsForEntity('IBLOCK_' . $iblockId . '_ELEMENT');
		$okSection = self::ensurePhraseFieldsForEntity('IBLOCK_' . $iblockId . '_SECTION');
		$okAutoEl = self::ensureAutoAtField('IBLOCK_' . $iblockId . '_ELEMENT');
		$okAutoSec = self::ensureAutoAtField('IBLOCK_' . $iblockId . '_SECTION');
		$okSkipEl = self::ensureAutoSkipField('IBLOCK_' . $iblockId . '_ELEMENT');
		$okSkipSec = self::ensureAutoSkipField('IBLOCK_' . $iblockId . '_SECTION');

		return $okElement && $okSection && $okAutoEl && $okAutoSec && $okSkipEl && $okSkipSec;
	}

	protected static function ensureAutoSkipField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::AUTO_SKIP_FIELD,
		])->Fetch();
		if ($exists) {
			return true;
		}

		// CUserTypeEntity::Add probes the column with a failing SELECT; mysqli strict reporting turns it into a fatal.
		if (function_exists('mysqli_report')) {
			mysqli_report(MYSQLI_REPORT_OFF);
		}
		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::AUTO_SKIP_FIELD,
			'USER_TYPE_ID' => 'boolean',
			'XML_ID' => self::AUTO_SKIP_FIELD,
			'SORT' => 125,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'I',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'DEFAULT_VALUE' => 0,
				'DISPLAY' => 'CHECKBOX',
				'LABEL' => ['', ''],
				'LABEL_CHECKBOX' => 'Не прорабатывать автоматически',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: не прорабатывать автоматически', 'en' => 'Titlo: skip auto processing'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo: без авто', 'en' => 'Titlo no auto'],
			'LIST_FILTER_LABEL' => ['ru' => 'Без автопроработки', 'en' => 'Skip auto'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => strpos($entityId, '_ELEMENT') !== false
					? 'Товар не попадает в списки автопроработки описаний'
					: 'Категория не попадает в списки автопроработки (обычно — дочерние «…, Китай» с той же фразой, что у родителя)',
				'en' => 'Hidden from auto processing lists',
			],
		]);

		return (bool) $id;
	}

	/**
	 * @param int[] $sectionIds
	 */
	public static function setSectionAutoSkip(array $sectionIds, bool $skip): int
	{
		if (!Loader::includeModule('iblock')) {
			return 0;
		}
		self::ensurePhraseField();
		$iblockId = Config::iblockId();
		$n = 0;
		foreach (array_unique(array_map('intval', $sectionIds)) as $id) {
			if ($id <= 0) {
				continue;
			}
			$GLOBALS['USER_FIELD_MANAGER']->Update('IBLOCK_' . $iblockId . '_SECTION', $id, [
				self::AUTO_SKIP_FIELD => $skip ? 1 : 0,
			]);
			$n++;
		}
		return $n;
	}

	/**
	 * @param int[] $elementIds
	 */
	public static function setElementAutoSkip(array $elementIds, bool $skip): int
	{
		if (!Loader::includeModule('iblock')) {
			return 0;
		}
		self::ensurePhraseField();
		$iblockId = Config::iblockId();
		$n = 0;
		foreach (array_unique(array_map('intval', $elementIds)) as $id) {
			if ($id <= 0) {
				continue;
			}
			$GLOBALS['USER_FIELD_MANAGER']->Update('IBLOCK_' . $iblockId . '_ELEMENT', $id, [
				self::AUTO_SKIP_FIELD => $skip ? 1 : 0,
			]);
			$n++;
		}
		return $n;
	}

	public static function isElementAutoSkipped(int $elementId): bool
	{
		if ($elementId <= 0 || !Loader::includeModule('iblock')) {
			return false;
		}
		self::ensurePhraseField();
		$iblockId = Config::iblockId();
		$vals = $GLOBALS['USER_FIELD_MANAGER']->GetUserFields('IBLOCK_' . $iblockId . '_ELEMENT', $elementId);
		return (int) ($vals[self::AUTO_SKIP_FIELD]['VALUE'] ?? 0) === 1;
	}

	/**
	 * UF фраз для секций (категорий).
	 */
	public static function ensureSectionPhraseField(int $iblockId = 0): bool
	{
		if (!Loader::includeModule('iblock')) {
			return false;
		}
		$iblockId = $iblockId > 0 ? $iblockId : Config::iblockId();
		if ($iblockId <= 0) {
			return false;
		}
		return self::ensurePhraseFieldsForEntity('IBLOCK_' . $iblockId . '_SECTION');
	}

	protected static function ensurePhraseFieldsForEntity(string $entityId): bool
	{
		$okPhrase = self::ensureStringField($entityId);
		$okSkip = self::ensureSkipField($entityId);
		$okAt = self::ensurePhraseAtField($entityId);
		$okOrig = self::ensureNameOrigField($entityId);

		return $okPhrase && $okSkip && $okAt && $okOrig;
	}

	protected static function ensureStringField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::PHRASE_FIELD,
		])->Fetch();

		if ($exists) {
			self::bumpPhraseMaxLength((int) ($exists['ID'] ?? 0), (array) ($exists['SETTINGS'] ?? []));
			return true;
		}

		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::PHRASE_FIELD,
			'USER_TYPE_ID' => 'string',
			'XML_ID' => self::PHRASE_FIELD,
			'SORT' => 100,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'S',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'SIZE' => 80,
				'ROWS' => 1,
				'MIN_LENGTH' => 0,
				'MAX_LENGTH' => self::PHRASE_MAX_LEN,
				'DEFAULT_VALUE' => '',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: фраза для релевантности', 'en' => 'Titlo relevance phrase'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo-фраза', 'en' => 'Titlo phrase'],
			'LIST_FILTER_LABEL' => ['ru' => 'Titlo-фраза', 'en' => 'Titlo phrase'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => 'Ключевая фраза для анализа Titlo (стандарт ≈50 символов; свой промпт — до ' . self::PHRASE_MAX_LEN . ')',
				'en' => 'Titlo relevance phrase (default prompts ≈50; custom up to ' . self::PHRASE_MAX_LEN . ')',
			],
		]);

		return (bool) $id;
	}

	/**
	 * Поднять MAX_LENGTH UF_TITLO_PHRASE до PHRASE_MAX_LEN (разово при ensure).
	 *
	 * @param array<string, mixed> $settings
	 */
	protected static function bumpPhraseMaxLength(int $fieldId, array $settings): void
	{
		if ($fieldId <= 0) {
			return;
		}
		$cur = (int) ($settings['MAX_LENGTH'] ?? 0);
		if ($cur >= self::PHRASE_MAX_LEN) {
			return;
		}
		$settings['MAX_LENGTH'] = self::PHRASE_MAX_LEN;
		if ((int) ($settings['SIZE'] ?? 0) < 80) {
			$settings['SIZE'] = 80;
		}
		$oUserType = new \CUserTypeEntity();
		$oUserType->Update($fieldId, [
			'SETTINGS' => $settings,
			'HELP_MESSAGE' => [
				'ru' => 'Ключевая фраза для анализа Titlo (стандарт ≈50 символов; свой промпт — до ' . self::PHRASE_MAX_LEN . ')',
				'en' => 'Titlo relevance phrase (default prompts ≈50; custom up to ' . self::PHRASE_MAX_LEN . ')',
			],
		]);
	}

	protected static function ensureNameOrigField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::NAME_ORIG_FIELD,
		])->Fetch();

		if ($exists) {
			return true;
		}

		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::NAME_ORIG_FIELD,
			'USER_TYPE_ID' => 'string',
			'XML_ID' => self::NAME_ORIG_FIELD,
			'SORT' => 106,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'N',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'SIZE' => 60,
				'ROWS' => 1,
				'REGEXP' => '',
				'MIN_LENGTH' => 0,
				'MAX_LENGTH' => 255,
				'DEFAULT_VALUE' => '',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: оригинальное название', 'en' => 'Titlo: original name'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo: NAME orig', 'en' => 'Titlo NAME orig'],
			'LIST_FILTER_LABEL' => ['ru' => 'Оригинал NAME', 'en' => 'Original NAME'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => 'Копия NAME до замены короткой фразой (кнопка «В название»)',
				'en' => 'NAME backup before applying short phrase',
			],
		]);

		return (bool) $id;
	}

	protected static function ensureSkipField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::SKIP_FIELD,
		])->Fetch();

		if ($exists) {
			return true;
		}

		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::SKIP_FIELD,
			'USER_TYPE_ID' => 'boolean',
			'XML_ID' => self::SKIP_FIELD,
			'SORT' => 110,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'I',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'DEFAULT_VALUE' => 0,
				'DISPLAY' => 'CHECKBOX',
				'LABEL' => ['', ''],
				'LABEL_CHECKBOX' => 'Не прорабатывать название',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: не прорабатывать название', 'en' => 'Titlo: skip name'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo: skip', 'en' => 'Titlo skip'],
			'LIST_FILTER_LABEL' => ['ru' => 'Не прорабатывать', 'en' => 'Skip'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => 'Исключается из очереди проверки названий',
				'en' => 'Exclude from name-check queue',
			],
		]);

		return (bool) $id;
	}

	protected static function ensurePhraseAtField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::PHRASE_AT_FIELD,
		])->Fetch();

		if ($exists) {
			return true;
		}

		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::PHRASE_AT_FIELD,
			'USER_TYPE_ID' => 'datetime',
			'XML_ID' => self::PHRASE_AT_FIELD,
			'SORT' => 105,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'N',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'DEFAULT_VALUE' => [
					'TYPE' => 'NONE',
					'VALUE' => '',
				],
				'USE_SECOND' => 'Y',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: дата проработки названия', 'en' => 'Titlo: phrase processed at'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo: проработано', 'en' => 'Titlo phrase at'],
			'LIST_FILTER_LABEL' => ['ru' => 'Проработано', 'en' => 'Processed at'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => 'Когда последний раз сохранили короткую фразу (генерация или вручную)',
				'en' => 'When the short phrase was last saved',
			],
		]);

		return (bool) $id;
	}

	protected static function ensureAutoAtField(string $entityId): bool
	{
		$exists = \CUserTypeEntity::GetList([], [
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::AUTO_AT_FIELD,
		])->Fetch();

		if ($exists) {
			return true;
		}

		$oUserType = new \CUserTypeEntity();
		$id = $oUserType->Add([
			'ENTITY_ID' => $entityId,
			'FIELD_NAME' => self::AUTO_AT_FIELD,
			'USER_TYPE_ID' => 'datetime',
			'XML_ID' => self::AUTO_AT_FIELD,
			'SORT' => 120,
			'MULTIPLE' => 'N',
			'MANDATORY' => 'N',
			'SHOW_FILTER' => 'N',
			'SHOW_IN_LIST' => 'Y',
			'EDIT_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'N',
			'SETTINGS' => [
				'DEFAULT_VALUE' => [
					'TYPE' => 'NONE',
					'VALUE' => '',
				],
				'USE_SECOND' => 'Y',
			],
			'EDIT_FORM_LABEL' => ['ru' => 'Titlo: дата автопроработки', 'en' => 'Titlo: auto-processed at'],
			'LIST_COLUMN_LABEL' => ['ru' => 'Titlo: авто', 'en' => 'Titlo auto'],
			'LIST_FILTER_LABEL' => ['ru' => 'Автопроработка', 'en' => 'Auto at'],
			'ERROR_MESSAGE' => ['ru' => '', 'en' => ''],
			'HELP_MESSAGE' => [
				'ru' => 'Когда последний раз прошла автоматическая проработка (анализ + описания)',
				'en' => 'When auto relevance + text generation last finished',
			],
		]);

		return (bool) $id;
	}

	/**
	 * Нормализация datetime UF → 'd.m.Y H:i' или ''.
	 *
	 * @param mixed $raw
	 */
	public static function formatPhraseAt($raw): string
	{
		if ($raw === null || $raw === '' || $raw === false) {
			return '';
		}
		if (is_array($raw)) {
			$raw = $raw['VALUE'] ?? reset($raw);
		}
		$s = trim((string) $raw);
		if ($s === '' || $s === '0000-00-00 00:00:00' || $s === '0000-00-00') {
			return '';
		}
		$ts = strtotime($s);
		if ($ts === false) {
			// Bitrix culture: 15.09.2026 22:30:00
			$ts = MakeTimeStamp($s);
		}
		if (!$ts) {
			return $s;
		}
		return date('d.m.Y H:i', (int) $ts);
	}

	public static function isSkipValue($raw): bool
	{
		if (is_bool($raw)) {
			return $raw;
		}
		$v = is_array($raw) ? ($raw['VALUE'] ?? reset($raw)) : $raw;
		return $v === 1 || $v === '1' || $v === true || $v === 'Y' || $v === 'y';
	}
}
