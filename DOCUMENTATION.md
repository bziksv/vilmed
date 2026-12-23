# Документация проекта VILMED

## Обзор

**VILMED** — интернет-магазин профессионального медицинского оборудования ([vilmed.ru](https://vilmed.ru)).

- Более 15 000 товаров
- Доставка по России
- Каталог по медицинским направлениям (ветеринария, ЛОР, офтальмология, хирургия, эндоскопия и др.)
- Контактный телефон на сайте: +7 (499) 113-02-79

Проект построен на **1C-Bitrix: Управление сайтом** с решением **ALTOP «Электроинструмент»** (шаблон `elektro_flat`).

---

## Технологический стек

| Компонент | Версия / описание |
|-----------|-------------------|
| CMS | 1C-Bitrix **22.0.400** (от 29.06.2022) |
| PHP | mod_php5 (по `.htaccess`) |
| БД | MySQL, кодировка `utf8` / `utf8_unicode_ci` |
| Веб-сервер | Apache (mod_rewrite, mod_php5) |
| Frontend | jQuery, Slick, Fancybox, Font Awesome, LESS |
| Решение | `altop.elektroinstrument` |
| Шаблон | `bitrix/templates/elektro_flat` («Flat шаблон») |
| Git remote | `git@github.com:bziksv/vilmed.git` |
| Боевой сервер | `217.28.220.186` (vilmed.ru) |

---

## Структура репозитория

```
vilmed/
├── vilmed.ru/              # Корень сайта (document root)
│   ├── bitrix/             # Ядро Bitrix, модули, шаблон, php_interface
│   ├── catalog/            # Каталог товаров (SEF: /catalog/)
│   ├── product/            # Карточки товаров (SEF: /product/)
│   ├── personal/           # Личный кабинет, корзина, заказы
│   ├── include/            # Подключаемые блоки главной и внутренних страниц
│   ├── ajax/               # AJAX-обработчики корзины и сравнения
│   ├── api/                # Служебные API-скрипты
│   ├── category-finder/    # Внутренний инструмент SEO/каталога
│   ├── generator-torgovych-predlozheniy/  # Генератор SKU
│   ├── about/, contacts/, delivery/, news/, vendors/ …  # Контентные разделы
│   └── urlrewrite.php      # ЧПУ-маршрутизация
├── vilmed.gz               # Архив бэкапа (~11 ГБ)
└── Логи сервера/           # Access/error-логи frontend и backend
```

> Кастомизация: `bitrix/php_interface/`, шаблон `elektro_flat`, компоненты `altop:*`, плюс `local/modules/` (например `prime.alerts`).

---

## Архитектура сайта

```mermaid
flowchart TB
    subgraph Client
        Browser[Браузер]
    end

    subgraph Apache
        HT[.htaccess<br/>HTTPS, редиректы, ЧПУ]
        UR[urlrewrite.php]
    end

    subgraph Bitrix
        Init[php_interface/init.php]
        Template[elektro_flat]
        Catalog[bitrix:catalog]
        Sale[bitrix:sale.*]
        IBlock[Инфоблоки]
    end

    subgraph External
        Yandex[Яндекс.Маркет / Метрика]
        Roistat[Roistat]
        Botfaqtor[Botfaqtor]
        ImportXML[esol.importxml]
        OneC[1C обмен]
    end

    Browser --> HT --> UR --> Init
    Init --> Template
    Template --> Catalog
    Template --> Sale
    Catalog --> IBlock
    Sale --> IBlock
    ImportXML --> IBlock
    OneC --> IBlock
    Init --> Roistat
    Template --> Yandex
    Template --> Botfaqtor
```

### Два URL-каталога

На сайте используются **два SEF-префикса** для одного инфоблока каталога (ID 24):

| URL | Назначение | SEF-шаблон элемента |
|-----|------------|---------------------|
| `/catalog/` | Основной каталог с разделами | `#SECTION_CODE#/#ELEMENT_CODE#/` |
| `/product/` | Короткие URL карточек товаров | `#ELEMENT_CODE#/` |

Массовые 301-редиректы в `.htaccess` переводят часть старых URL из `/catalog/` в `/product/`.

---

## Разделы сайта

| Путь | Компонент / назначение |
|------|------------------------|
| `/` | Главная страница |
| `/catalog/` | `bitrix:catalog` — основной каталог |
| `/product/` | `bitrix:catalog` — карточки товаров |
| `/personal/` | `bitrix:sale.personal.section` — ЛК, корзина, заказы |
| `/vendors/` | `bitrix:news` (шаблон `vendors`) — производители |
| `/news/` | Новости |
| `/promotions/` | Акции |
| `/reviews/` | Отзывы |
| `/about/`, `/contacts/`, `/delivery/`, `/payments/`, `/returns/`, `/warranty/`, `/faq/`, `/howtobuy/` | Информационные страницы |
| `/auth/` | Авторизация |
| `/map/` | Карта сайта |
| `/rest/` | Bitrix REST API |

Маршруты заданы в `vilmed.ru/urlrewrite.php`.

---

## Инфоблоки (основные ID)

ID инфоблоков зашиты в коде компонентов и include-файлах:

| ID | Назначение | Где используется |
|----|------------|------------------|
| **24** | Основной каталог товаров | `/catalog/`, `/product/`, include-блоки |
| **16** | Торговые предложения (SKU) | `generator-torgovych-predlozheniy` |
| **17** | Отзывы к товарам | параметр `IBLOCK_ID_REVIEWS` в каталоге |
| **13** | Производители / бренды | `/vendors/`, `/api/brand/` |
| **23** | SEO-фильтры | `USE_FILTER_SEO_IBLOCK` |
| **3** | Форма «Узнать цену» | `include/form_ask_price.php` |
| **25** | Форма «Подобрать аналог» | `include/form_ask_analog.php` |
| **7** | Геолокация / доставка | `include/geolocation.php` |
| **21** | Слайдер | `include/slider.php` |
| **19** | Новости | `include/news_*.php` |
| **18** | Акции | `include/promotions.php` |
| **20** | Отзывы (блок) | `include/reviews_*.php` |
| **22** | Контактная форма | `include/form_contact.php` |

Тип инфоблока каталога: `catalog`.

---

## Шаблон `elektro_flat`

Путь: `bitrix/templates/elektro_flat/`

### Ключевые файлы

- `header.php`, `footer.php` — каркас страницы, подключение CSS/JS, Open Graph
- `template_styles.css`, `colors.css` — стили
- `js/main.js`, `script.js` — клиентская логика
- `components/` — переопределения шаблонов компонентов Bitrix и ALTOP

### Кастомная шапка (`floating-header`)

Подключается в `header.php` (на всех хостах) двумя файлами:

- `css/floating-header.css`, `js/floating-header.js`

Что делает (JS работает поверх существующего DOM, без правок разметки шаблона):

- **Плавающая (sticky) шапка** при скролле: логотип, кнопка «Каталог» (выезжающее off-canvas меню разделов), быстрый поиск, город, телефон, иконки кабинета/сравнения/избранного/корзины.
- **Быстрый поиск** (в плавающей и статичной шапке): JSON API `/ajax/search.php`, исправление раскладки (ЙЦУКЕН⇄QWERTY), опечаток (Левенштейн по словарю категорий), транслитерация брендов; в выпадашке — **фильтр по категориям** (чипы с количеством). На странице `/catalog/?q=` — те же чипы + поле «Фильтр категорий», параметр `section_id`. Нативный дропдаун `.title-search-result` скрыт.
- **Перекомпоновка статичной шапки:** строка поиска укорочена (`#altop_search` = `calc(100% - 170px)`), блок «Время работы» (`.vilmed-hdr-sched-moved`, `position:absolute; right:14px`) перенесён правее, иконки кабинета (сетка 2×2) — рядом, город/телефон прижаты вправо; кнопка «Заказать звонок» и левый рейл `.foot_panel_all` скрыты (CSS). Зарезервированная ширина (170px) и `right:14px` подобраны так, чтобы расписание не наезжало ни на поиск, ни на иконки.
- **Время работы** генерируется автоматически по дню/времени (ПН–ПТ 09:00–19:00): «Сегодня до 19:00» / «Сегодня выходной — В ПН с 09:00 до 19:00» и т.п. Время берётся из браузера пользователя.
- Счётчики корзины/сравнения/избранного зеркалятся в иконки через `MutationObserver`.
- **Мобильная шапка** (≤787px): статичная шапка скрыта, плавающая всегда видна; кнопка «Каталог» = бургер (открывает off-canvas меню); поиск — иконка-лупа, по клику открывается полоса на всю ширину.

> **Адаптивные брейкпоинты проекта** (используются в `floating-header.css`): `≤600px` — узкий телефон, `≤787px` — мобайл/планшет (главный мобильный порог), `≥992px` — десктоп (раскладка галереи карточки). Десктоп-правки шапки проверять и на 1024px, и на 1280px.

> **Эмуляция в браузер-MCP** на этом проекте часто игнорирует `Emulation.setDeviceMetricsOverride` (рендер идёт в реальной ширине окна, `innerWidth` ≠ заданной). Надёжнее проверять геометрию замером `getBoundingClientRect()` и сверять с реальной `clientWidth`, а не доверять заданной ширине эмуляции.

> Деплой правок шапки: правка глобальная (в `<head>` всех страниц) — после `git push` на сервере `INVALIDATE_HOME=1 bash tools/perf/prod-deploy.sh` (FLUSHDB сбрасывает managed-кеш, композит перегенерируется на следующем визите).

### Страница раздела каталога — список подкатегорий

- Блок `bitrix:catalog.section.list` (карточки подкатегорий, `#catalog-section-list`) остаётся в штатном месте в `components/bitrix/catalog/.default/section.php` — **над списком товаров** (PHP-шаблон не перемещали).
- JS (`floating-header.js`, отдельный IIFE в конце файла) + CSS (`floating-header.css`) добавляют поверх блока, **не трогая разметку**:
  - **«первые 12 + Показать ещё»**: каждый список `.catalog-section-childs` сворачивается до 12 карточек (класс `.vilmed-cats-collapsed`, CSS-правило `.catalog-section-childs.vilmed-cats-collapsed > .catalog-section-child:nth-child(n+13)`), кнопка `.vilmed-cats-more` разворачивает полностью. Лимит задан константой `LIMIT` в IIFE — **менять и в JS (`LIMIT`), и в CSS (`nth-child`) синхронно.**
  - **Фильтр по категориям** `.vilmed-cats-filter` — поле поиска над списком, **видно только на мобиле** (≤787px); фильтрует карточки и группы по названию (ё-нечувствительно), на время фильтра лимит снимается. Состояние «развёрнуто» запоминается (`expanded`), кнопка `.vilmed-cats-more` прячется, а не удаляется, — чтобы вернуться после сброса фильтра.
- Блок `.tag_menu` («Популярные категории» из левого сайдбара) **скрыт на мобиле** (`@media (max-width: 787px)`) — на узких экранах сайдбар сваливался наверх и давал пустоту.

### Карточка товара (`bitrix:catalog.element`, шаблон `.default`)

Доработки карточки. Часть — правки PHP-шаблонов, часть — наложение через `floating-header.js`/`.css` поверх готового DOM.

**Файлы:**

| Файл | Что изменено |
|------|--------------|
| `components/.../catalog.element/.default/template.php` | способы оплаты (SVG-иконки вместо VISA/MasterCard), уведомление в табе «Характеристики» (`.vilmed-spec__alert`), форматирование «Комплектации»; **удалены** вкладка «Отзывы и вопросы» и форма отзыва |
| `components/.../catalog.element/.default/component_epilog.php` | **удалён** блок `#catalog-reviews-from` (компонент `altop:catalog.reviews.list`) |
| `components/bitrix/catalog/.default/element.php` | блок **«С этим товаром покупают»** (`//ALSO_BUY//`) перед «Похожими» |
| `product/index.php` | `USE_COMPARE` = `Y` (вернули кнопку «Сравнить» на карточке) |
| `header.php` | лайтбокс `product-lightbox.css/js` подключается **только на карточке** (`isProductDetail()`); на карточке к `.page-wrapper` добавляется класс `.vilmed-product` |
| `css/floating-header.css` | стили: артикул в блоке цены, скрытие звёзд рейтинга, кнопки «Сравнить/Отложить», способы оплаты, вертикальная лента миниатюр (десктоп) |
| `js/floating-header.js` | `placeArticleInPrice()` переносит `.catalog-detail-article` в блок цены и прячет `.article_rating` |

**Ключевые детали:**

- **«С этим товаром покупают»** — встроенная аналитика заказов Bitrix: `\Bitrix\Sale\Internals\Product2ProductTable` (таблица `b_sale_product2product`), фильтр по `PARENT_PRODUCT_ID`. Блок **рендерится только если есть данные о совместных покупках** — на товарах без статистики его не будет (это не баг).
- **Лайтбокс галереи** (`js/product-lightbox.js` + `css/product-lightbox.css`) — собственный, заменяет fancybox 1.3.1. Перехват клика по `.catalog-detail-images` в фазе capture, свайп пальцем (`touchmove` non-passive + `preventDefault`), превью снизу, закрытие по фону/Esc. Класс блокировки скролла — `html.vlb-lock`.
- **Миниатюры галереи** на десктопе (`@media min-width: 992px`): `.catalog-detail-pictures` → flex-row, главное фото слева, `.more_photo` — вертикальная лента справа (96px). На планшете/мобиле миниатюры остаются под фото.
- **Ряд «галерея | Тип | цена»** (десктоп ≥992px): внешний `.catalog-detail` и внутренний ряд — flex. Галерея ≤440px (фото ≤330 + лента 96), чтобы главное фото не наезжало на превью. Цена `.price_buy_detail` = 280px (хватает на «Цена + qty»). «Тип» (`.catalog-detail-offers`) в рамке (`border:1px solid #dee0ee`, radius 4px), высота тянется до блока цены (`align-self:stretch`). Без SKU галерея растягивается до цены (фото max-height 520px), блок покупки справа. Критичные правила дублируются inline `#vilmed-product-cols` в `catalog.element` — иначе Bitrix `template_*.css` бандл продолжает отдавать старые ширины.
- **Пустые `alt` у картинок в описаниях** (Яндекс): разовый скрипт `.local/fix-empty-img-alts.php` — патчит `DETAIL_TEXT` / свойства / `b_file.DESCRIPTION` по whitelist имён файлов; на prod запускать через SSH (`php /tmp/fix-empty-img-alts.php`).
- **Кнопки «Купить/Купить в 1 клик/Сравнить/Отложить»** выровнены по ширине: базовые стили `.compare_delay` дают ряд 50/50 (`flex: 1 1 0`, `flex-wrap: nowrap`); на мобиле (≤787px) «Купить» растянут на всю ширину (override `display:table` темы), ≤600px — «Сравнить/Отложить» друг под другом.
- **Цена + количество в один ряд** (`js/floating-header.js`): `.qnt_cont` переносится из `.catalog-detail-buy` в `.vmd-price-row` рядом с ценой, артикул — строкой под ценой (`.vmd-article-below`). Вид степпера (−/+ + инпут) воссоздан в `css/floating-header.css` для `.vmd-price-row .qnt_cont`, т.к. родные стили темы привязаны к `.buy_more_detail`. Товары с торговыми предложениями (SKU) пропускаются.

### Оформление описания товара (`.vmd-desc`)

Дизайн-система для детального описания: заголовки, карточки преимуществ, таблица ТТХ (zebra), callout-примечания (info/warn/accent), FAQ на `<details>`, CTA-форма «цена по запросу». Всё изолировано под `.vmd-desc`.

| Файл | Назначение |
|------|------------|
| `css/vmd-description.css` | Переносимый scoped-CSS. Подключается в `header.php` на карточке товара и в `/catalog/...`. |
| `css/VMD-DESCRIPTION.md` | **Полная документация**: справочник всех классов, иконки (line-SVG в стиле Lucide), готовый скелет и **промт для генерации описаний**. |

- Контент кладётся в **детальный текст товара** (HTML-исходник), обёрнутый в `<article class="vmd-desc">…</article>`.
- Иконки — инлайновый `<svg>` в line-стиле (Lucide, MIT): `viewBox="0 0 24 24" fill="none" stroke="currentColor"`; цвет наследуется от блока (красный в карточках, синий/жёлтый в callout).
- **Админка:** визуальный редактор Bitrix по умолчанию вырезает `<svg>`. Разрешение: `local/js/vilmed/admin-allow-svg.js` + `local/php_interface/include/vilmed_admin_svg.php` (см. `VMD-DESCRIPTION.md`).
- JS на витрине не нужен (FAQ — нативный `<details>`).
- Превью полного вида (на dev): `_vmd-preview.html` в корне — статичный снимок страницы товара с вставленным оформленным описанием (генерируется `.local/content-mockups/build_fullpage.py`).

### Настройки решения

В `header.php` подключается компонент `altop:settings`, который загружает глобальный массив `$arSetting` (оформление, хлебные крошки, расположение корзины и т.д.).

Модуль `altop.elektroinstrument` отвечает за:
- фон сайта (`CElektroinstrument::getBackground`)
- canonical URL (`CElektroinstrument::SetCannonicalURL`)
- параметры решения в админке

---

## Компоненты ALTOP

Кастомные компоненты в `bitrix/components/altop/`:

| Компонент | Назначение |
|-----------|------------|
| `altop:settings` | Настройки темы/решения |
| `altop:search.title` | Живой поиск в шапке |
| `altop:geolocation` / `geolocation.delivery` | Определение города и условий доставки |
| `altop:buy.one.click` | Покупка в один клик |
| `altop:catalog.reviews` / `catalog.reviews.list` | Отзывы к товарам |
| `altop:forms` | Формы обратной связи |
| `altop:user` | Блок пользователя |

---

## Установленные модули

### Решение и тема
- `altop.elektroinstrument` — базовое решение интернет-магазина

### Каталог и обмен
- `esol.importxml` — импорт каталога из XML (cron)
- `askaron.pro1c` — интеграция с 1С
- `yandex.market` — Яндекс.Маркет

### SEO и производительность
- `arturgolubev.cssinliner` — инлайн CSS. В `include.php` кеш стилей пишется в файл (`bitrix/cache/arturgolubev.cssinliner/`), без `CPHPCache::StartDataCache()`: тот вызывал `ob_start()` из `OnEndBufferContent` и на промахе кеша отдавал пустой HTTP 500 (PHP 8). При обновлении модуля патч нужно вернуть.
- `arturgolubev.htmlcompressor` — сжатие HTML
- `delight.webpconverter` — конвертация в WebP
- `dev2fun.imagecompress` — сжатие изображений
- `prime.smartbanners` — smart-баннеры

### Прочее
- `asd.iblock` — расширения инфоблоков
- `askaron.agents` — агенты
- `niges.cookiesaccept` — cookie-баннер
- `prime.alerts` (1.2.2) — политика e-mail (запрет иностранных доменов на регистрации/заказе), `local/modules/prime.alerts/`. Frontend (`OnEndBufferContent`) инжектит CSS/JS **только** в HTML с `</body>` / не в AJAX — иначе ломает JSON («Купить в 1 клик», выбор города на оформлении).
- `titlo.relevance` (1.1.0) — интеграция с Titlo Shop API: релевантность + генерация анонса/детального/категории + **проверка названий** (`UF_TITLO_PHRASE`, до 50 символов через DeepSeek; кнопка «В название» пишет фразу в `NAME`, оригинал — в `UF_TITLO_NAME_ORIG`). Модуль: `local/modules/titlo.relevance/`. Админка: Сервисы → «Titlo: тексты» → `/bitrix/admin/titlo_relevance_single.php`, `/bitrix/admin/titlo_relevance_names.php`, `/bitrix/admin/titlo_relevance_section_names.php`. Настройки: API base URL + Bearer-ключ из кабинета (`/integration/api-keys`). Пишет в IB 24: товар `PREVIEW_TEXT`/`DETAIL_TEXT`/`UF_TITLO_PHRASE`/`NAME`, категория `DESCRIPTION`/`NAME`. Очередь `titlo_relevance_queue` + агент `Titlo\Relevance\Agent` (ожидание анализа/генерации в кабинете — до 1 ч с начала шага; временные 5xx/429/таймауты при опросе статуса не валят задание, а пишут пометку и повторяют; ожидание в очереди кабинета (`queued`) — до 7 суток (`WAIT_QUEUED_MAX_SEC`); раз в 10 мин агент продолжает упавшие на ожидании задания (в т.ч. «не взял задание»), если кабинет их доделал или ещё держит — `BatchQueue::resumeFinishedInCabinet`, без нового анализа) — задел под массовую проработку. HTML из AI проходит `CatalogRepository::sanitizeCatalogHtml()` (обёртка Lucide `.ic`→`<svg>`, FAQ `<summary>`→`<details>`, `<mark>`→`<span class="vmd-mark">`, `;` между атрибутами). Пересанитизация уже сохранённых текстов: `php tools/perf/fix-w3c-vmd-html.php`. Runtime-дочистка буфера: `vilmedFixVmdMarkup` / `vilmedEscapeScriptHtmlEndTags` в `include/vilmed_perf.php`. В ручной проработке (`titlo_relevance_single.php`) режим `full`/`refine` берётся из выбранного промпта (`Prompts::batchRunModeForPromptId`) — иначе промпты «повторная доработка» отклонялись с «промпт не подходит к режиму очереди». Поля текстов каталога задаются в настройках модуля (`text_field_preview` / `text_field_detail` / `text_field_section`): по умолчанию `PREVIEW_TEXT`, `DETAIL_TEXT`, `DESCRIPTION`; для нестандартного сайта — `UF_*` или свойство `PROP:CODE`. PHP 8.3: в ProductDuplicates/SectionDuplicates убраны вложенные ternary без скобок (ошибка совместимости на kosmamed). Списки UF/свойств в настройках зависят от заполненного iblock_id. Чтение и запись идут в выбранные поля. UX (Конькова): публичная «ссылка» history открывается в новой вкладке; одна ссылка «Открыть на проде»; в режиме категории — дерево «Выбрать категорию»; в проверке названий «Сохранить правку» только для ручного UF. **Дубли категорий** (`/bitrix/admin/titlo_relevance_section_duplicates.php`, `lib/SectionDuplicates.php`): название разбирается на основы слов (IDF-вес), бренды/модели, размеры/серии и страны. Дубль — одинаковое название в другой ветке, товары (с подразделами) совпадают ≥80% при сходстве слов ≥50%, или взвешенный Jaccard слов ≥ порога. Не дубли: разные бренды/модели и одиночные заглавные буквы-серии («набор А/Б»). Отдельный тип «линейка» (`variants`): дети одного родителя с тем же смыслом и брендом, которые отличаются только размером/серией (0, 2/0, М 1,5) или страной, плюс «X» → «X, Япония». Эталон линейки — общий родитель, варианты закрываются кнопкой «Эталон + закрыть остальных». У каждого раздела выводится H1. Источник выбирается на странице («H1 из:», опция `section_h1_source`): по умолчанию SEO-поле инфоблока `SECTION_PAGE_TITLE` (таблица `b_iblock_section_iprop`), также SEO `SECTION_META_TITLE`, `NAME` или любое строковое UF раздела. При совпадении с эталоном ставится метка «H1 как у эталона». В стемминге окончания «-ия/-ии/-ию» сводятся к «-ия», поэтому «Эндоскопия» ≠ «Эндоскопы». Кнопка «Оставить как есть» есть и у дублей товаров, и у дублей категорий (`lib/DupIgnore.php`, таблица `titlo_relevance_dup_ignore`, AJAX `dup_ignore` / `dup_unignore`). Она скрывает группу из открытых, ничего не меняя в разделах и товарах. Такие группы видны в фильтре «Кластеры: оставлены как есть», там же кнопка «Вернуть в работу». Если в группе появится новый участник, она снова станет открытой. Исключаются разделы, которые не являются отдельной страницей. Первый уровень — быстрый предфильтр по корневому `.htaccess` (`lib/RedirectMap.php`: `Redirect`, `RedirectMatch`, безусловные `RewriteRule … [R]`, например `…-r/ → …`; на vilmed около 400 разделов). Второй — фактический HTTP-ответ каждого раздела из групп (`lib/UrlProbe.php`, curl_multi, без перехода по редиректу): 3xx на другой URL (любой источник — nginx, Apache, PHP, SEO-модули) или `canonical` на другой URL. Кеш HTTP-проверки — таблица `titlo_relevance_url_probe`, 7 дней; кнопка «Перепроверить URL» его сбрасывает. Пока проверка идёт, страница догружает результат автоматически. Настройки модуля: `url_probe` (Y/N), `url_probe_cookie` (cookie для прохода антибота; на vilmed `vm_ok=1`), `url_probe_ua`. Одинаковые названия с <30% общих товаров — отдельный тип «тёзки», они не склеиваются с копиями, массовых кнопок у таких групп нет. Эталон выбирается так: решение keep, затем больше товаров, затем ближе к корню. Фильтр по типу, у каждого раздела показаны путь, число товаров и метка «пустой». Перед закрытием раздела (одиночный noindex или «Эталон + закрыть остальных» / «Закрыть весь блок») страница вызывает `section_dup_orphans` (`SectionDuplicates::orphanProducts`). Метод ищет активные товары, у которых после закрытия не останется ни одной открытой категории. Открытая категория — активная, без noindex и без решения noindex. Если такие товары есть, показывается окно: в нём выбирается категория (эталон, предки закрываемых разделов или любой ID) и отмечаются товары. Дальше три варианта: «Добавить в категорию и закрыть», «Закрыть без добавления» или «Отмена». В группах «одно название — разные товары» есть одна массовая кнопка «Эталон + перенести товары»: она закрывает все разделы, кроме эталона, включая помеченные «другие товары», и через это же окно переносит товары, оставшиеся без категории. Группы дублей (товары и разделы) считаются в фоне и кешируются: `DupCache` запускает CLI `local/modules/titlo.relevance/cli/dup-build.php` (`/opt/php82/bin/php`, через `exec nohup`), прогресс и результат пишет в `local/var/titlo_dups/` (`E|S_<порог>.php`, `*_progress.php`; каталог в `.gitignore`, `bitrix/cache` не используется, его чистит деплой). Страница читает кеш (~0,1–0,4 с), решения и noindex подтягивает из БД при каждом показе. Если кеша для порога нет, пересчёт стартует сам и показывается панель с этапами и процентами. Кнопка «Пересчитать» пересобирает, а «Перепроверить URL» сначала сбрасывает HTTP-кеш. Ajax: `dup_build_start`, `dup_build_status`. Бюджет HTTP-проверки при пересчёте: товары 420 с, разделы 150 с; что не успели проверить, проверится при следующем пересчёте (кеш проверки 7 дней). Добавление идёт через `section_dup_attach` (`attachProducts`): категория добавляется дополнительной, основной раздел и URL товара не меняются. Затем обновляется фасетный индекс и пишется AuditLog `section_dup_attach_products`. Если шаблон URL товара содержит `#SECTION_…`, окно показывает предупреждение. В `parseName` короткая латиница (NSK, AND, BTL) — это бренд, а вариантом считаются только размерная сетка XS–XXXL и одиночные буквы. Латиница после слов «серии», «модель», «тип», «исполнение» — серия, то есть вариант (только для разделов; у товаров `parseName($s, false)` оставляет серию моделью). Поэтому «Угловые наконечники NSK» — отдельный брендовый раздел, а не линейка родителя. **Дубли товаров** (`/bitrix/admin/titlo_relevance_duplicates.php`, `ProductDuplicates`) проверяют весь каталог; раньше стоял `LIMIT 5000` и бралось только 5000 последних товаров из 28 490. Название разбирается так же, как у разделов (`SectionDuplicates::parseName`), с поправками для товаров (`parseProductName`):
  - число склеивается с единицей: «2шт», «45мм», «5вт»;
  - одиночная буква становится частью модели: «Star 5000 С», «CryoPen b»;
  - «Про/Plus/Max/Mini/Lite» — вариант модели;
  - «без X» — отдельный признак, который конфликтует с «X»;
  - цвет, возраст («детский/взрослый»), сторона, размер, форма («прямой/изогнутый»), «стерильный», «одноразовый» и число каналов — это варианты, а не смысловые слова.

  Типы групп:
  - `exact` — одинаковые названия;
  - `country` — страна указана только у одной карточки;
  - `similar` — взвешенный по IDF Jaccard не ниже порога; в подписи показана разница словами;
  - `homonym` — одно название, но свойство «Производитель» разное; массовых кнопок нет;
  - `lines` — одна модель в разных размерах или вариантах. Это разные товары: группа показывается только при фильтре «Тип», массовых кнопок нет. Исключение — галочка «Расширенный режим (линейки)» (`localStorage` `titlo_dup_ext`): линейки идут вместе с дублями, доступны массовые кнопки, эталон — вариант с наибольшим `SHOW_COUNTER`, у остальных показан процент просмотров от эталона. Линейка длиннее `LINE_MAX` = 200 не показывается.

  Разные бренды, модели и размеры дублями не считаются. Эталон выбирается так: решение keep, затем больше `SHOW_COUNTER`, затем длиннее `DETAIL_TEXT`, затем меньший ID. В строке показаны раздел, артикул (`CML2_ARTICLE` / `ARTNUMBER` …) и производитель (`MANUFACTURER` / `BRAND` …), число просмотров и длина описания. Если артикулы разные, выводится пометка «артикул другой». H1 выбирается из SEO `ELEMENT_PAGE_TITLE` (по умолчанию), META TITLE, NAME, строкового свойства или UF; опция `product_h1_source`, AJAX `dup_h1_source`. Карточки с редиректом в `.htaccess` или с фактическим 3xx/canonical (`UrlProbe`, бюджет 8 с на запрос, кеш 7 дней) исключаются. Линейки по HTTP не проверяются. Работают кнопки «Оставить как есть» и «Перепроверить URL». На vilmed: около 79 групп одинаковых названий, около 141 похожих, около 2 945 линеек; расчёт занимает примерно 4 с плюс HTTP-проверка.
- `arturgolubev.chatgpt` (6.2.0) — исходники в `bitrix/modules/arturgolubev.chatgpt/`. Публичные копии (admin/js/tools/theme) сняты на prod (uninstall файлов, 2026-10).
- `sng.secure` — безопасность
- `abtest` — A/B тестирование

---

## Кастомный PHP-код

### `bitrix/php_interface/init.php`

Точка входа для глобальной логики:

1. **301-редирект на lowercase URL** — все URL (кроме `/bitrix/`) приводятся к нижнему регистру
2. **Roistat** — при создании заказа в письмо добавляется cookie `roistat_visit`
3. Подключение `catalog_section_list_json.php` и `functions.php`

> В git отслеживается только `init.php`; остальные файлы `php_interface/` в `.gitignore`.

### `bitrix/php_interface/include/functions.php`

| Функция | Описание |
|---------|----------|
| `getSubSecions($IBLOCK_ID, $CODE)` | Получение дочерних разделов каталога |
| `isProductDetail()` | Проверка, что текущая страница — `/product/...` |
| `isCatalogDir()` | Проверка, что текущая страница — `/catalog/...` |

### `bitrix/php_interface/include/catalog_section_list_json.php`

Генерирует JSON-файл `catalog/data.json`: соответствие артикула (`CML2_ARTICLE`) и названий разделов каталога. Используется для внешних интеграций или внутренних скриптов.

### `bitrix/php_interface/after_connect_d7.php`

Настройки MySQL-сессии:
- `SET NAMES utf8`
- `collation_connection = utf8_unicode_ci`
- `sql_mode=''`
- `innodb_strict_mode=0`

---

## AJAX-обработчики

Папка `ajax/`:

| Файл | Назначение |
|------|------------|
| `add2basket.php` | Добавление товара в корзину |
| `add2delay.php` | Отложенные товары |
| `basket_line.php` | Мини-корзина в шапке |
| `delay_line.php` | Строка отложенных |
| `compare_line.php` | Блок сравнения |
| `popup.php` | Всплывающие окна |

---

## Служебные инструменты

### `/api/brand/index.php`

Скрипт синхронизации свойства «Производитель» (`MANUFACTURER`) в каталоге (IB 24) с инфоблоком брендов (IB 13). Берёт значение «Бренд» из `CML2_ATTRIBUTES` и привязывает элемент бренда.

> Запускается вручную, без авторизации. Рекомендуется ограничить доступ на уровне веб-сервера.

### `/generator-torgovych-predlozheniy/`

Генератор торговых предложений (SKU) для товаров без offers. Создаёт SKU в IB 16 на основе множественных свойств `ARTICLS` и `PRICES` родительского товара.

> Служебный скрипт для миграции/обслуживания каталога. Не предназначен для публичного доступа.

### `/category-finder/`

Внутренний инструмент (требует авторизации `NEED_AUTH`). Порт функционала **categoryfinder** из almamed (Shop-Script → Bitrix):

| Файл | Назначение |
|------|------------|
| `index.php` | UI: фильтры, таблица, экспорт |
| `scripts/CategoryFinderService.php` | Логика поиска, дубликатов, витрины |
| `scripts/server.php` | JSON API для DataTables |
| `scripts/update.php` | Сохранение `UF_WITHOUT_PROD` |
| `css/admin.css`, `js/admin.js` | Стили и фронт |

**Фильтры:** инфоблок, уровень, «свои» товары, «на витрине», название, активность, без редиректа (`CODE` не `-r`), `UF_WITHOUT_PROD`, **дубликаты** (по названию / CODE / совместный + порог схожести URL).

**Колонки:** уровень, ID, свои/подкат./в поддер./на витрине, название, CODE, ссылка, дубликаты (с подсветкой групп), чекбокс «Без товаров».

**Экспорт:** Excel через DataTables Buttons.

**Вёрстка:** для раздела задано `HIDE_LEFT_COLUMN=Y` в `.section.php` — левая колонка каталога скрыта, контент на полную ширину (`workarea-order`).

---

## Include-блоки (`include/`)

Переиспользуемые фрагменты, подключаемые на главной и внутренних страницах:

- `slider.php`, `banners_main.php` — слайдеры и баннеры
- `newproduct.php`, `saleleader.php`, `discount.php` — витрины товаров
- `recommend.php`, `linked.php`, `viewed_products.php` — рекомендации

> **Случайные товары без `ORDER BY RAND()` (с 2026-06-29).** Блоки `newproduct/saleleader/discount`
> (шаблон `filtered`) и `recommend` (шаблон `bigdata`) больше не используют `ELEMENT_SORT_FIELD=RAND`
> (он обнулял кеш). Теперь: кешируемая сортировка `ID DESC`, пул `PAGE_ELEMENT_COUNT=24` и кастомные
> параметры `VMD_RANDOM=Y` / `VMD_RANDOM_COUNT=4`. В `result_modifier.php` обоих шаблонов пул
> перемешивается в PHP и берутся первые N. `linked.php` использует тот же `filtered`, но без
> `VMD_RANDOM` → не затронут. Подробности: `.local/performance/SLOW-QUERY-ANALYSIS.md`.
- `sections.php`, `vendors_bottom.php` — каталог и бренды
- `form_*.php` — формы (обратный звонок, дешевле, под заказ и др.)
- `geolocation.php` — блок геолокации (`COMPOSITE_FRAME_MODE=Y` / `DYNAMIC`: иначе статичный композит без cookie снова открывает «Ваш город?» на каждом заходе; плюс JS-guard по `GEOLOCATION_CITY` / `GEOLOCATION_CONFIRMED`)
- `header_search.php` — поиск в шапке

---

## SEO и URL

### `.htaccess`

- Принудительный **HTTPS** (исключения: `/bitrix/admin/1c_exchange.php`, `/hand1CtoSite.php`)
- Редирект `www` → без `www`
- Добавление trailing slash
- Удаление `index.php` из URL
- Блокировка ряда IP-подсетей
- Сотни **301-редиректов** для SEO (миграция `/catalog/` → `/product/`, переименование разделов)
- Поддержка кириллических URL через `virtual_file_system.php`

### Canonical и Open Graph

В `header.php` настроены meta-теги Open Graph; canonical URL выставляется через `CElektroinstrument::SetCannonicalURL`.

### Внешняя аналитика

- **Roistat** — передача visit ID в письма о заказах (`cloud.roistat.com`, коллектор `clctr.roistat.com`)
- **Botfaqtor** — `_ab_id_=163177`, скрипт `cdn.botfaqtor.ru/one.js` (шлюз `gw2.botfaqtor.ru`)
- **Яндекс.Метрика** — `include/counter_2.php` (ID `55225453`), информер `informer.yandex.ru`
- **Яндекс.Карты / yastatic.net** — API Карт на выборе города и оформлении заказа; CDN статики `yastatic.net` (также виджет «Поделиться» `share2/share.js` в шапке)
- **Яндекс.Маркет** — модуль `yandex.market`, экспорт `/bitrix/services/ymarket/`

Список доменов третьих лиц для юр. документов (`/legal/…`): `local/php_interface/include/legal/third_parties_data.php` (рендер в правилах рекомендательных технологий и связанных политиках).

---

## Интеграции

| Система | Механизм |
|---------|----------|
| **1С** | Стандартный обмен Bitrix (`/bitrix/admin/1c_exchange.php`), модуль `askaron.pro1c` |
| **Импорт XML** | `esol.importxml`, cron: `bitrix/php_interface/include/esol.importxml/cron_events.php` |
| **Яндекс.Маркет** | Модуль `yandex.market`, YML-экспорт в `bitrix/catalog_export/` |
| **Roistat** | Cookie → поле `ROI_VISIT` в письме заказа |
| **Яндекс.Метрика** | Через модуль yandex.market |

---

## Личный кабинет и заказы

- Корзина: `/personal/cart/`
- Оформление: `/personal/order/make/`
- Оплата: `/personal/order/payment/`
- Компонент: `bitrix:sale.personal.section`
- Тип цены: `BASE`
- Склады: ID 1, 2

Формат валюты RUB (ru): `# &#8381;` (знак ₽ вместо «руб.»). Скрипт: `tools/perf/set-ruble-symbol.php`.

---

## Git

- Remote: `origin` → [github.com/bziksv/vilmed](https://github.com/bziksv/vilmed)
- Git-репозиторий находится в `vilmed.ru/.git` (не в корне `vilmed/`)
- Ветка: `main`
- Старый remote прошлого разработчика: `https://github.com/neeil1990/vilmed.git` — **не использовать**

### Первичная настройка (один раз)

```bash
cd ~/Documents/projects/vilmed/vilmed.ru
git remote set-url origin git@github.com:bziksv/vilmed.git
git branch -M main
git push -u origin main
```

### Ежедневный workflow (как в almamed)

```bash
cd ~/Documents/projects/vilmed/vilmed.ru
git add -A
git status --short | wc -l
git commit -m "updated"
git push origin main
```

> `git status --short | wc -l` — быстрая проверка, сколько файлов попало в коммит.

### Локальная копия — что не хранить

На диске **не держим** (тянем с боевого `217.28.220.186` при необходимости):

| Папка | Назначение |
|-------|------------|
| `upload/` | Медиа, картинки товаров (~10 ГБ) |
| `bitrix/html_pages/` | Композитный кеш страниц |
| `bitrix/cache/`, `managed_cache/`, `stack_cache/` | Runtime-кеш |
| `bitrix/backup/`, `bitrix/catalog_export/` | Бэкапы и выгрузки |
| `Логи сервера/` | Логи nginx/apache (вне git) |

Подтянуть медиа с прода:

```bash
rsync -avz user@217.28.220.186:/var/www/.../upload/ ~/Documents/projects/vilmed/vilmed.ru/upload/
```

Дамп БД для local: `vilmed_ru.sql` в корне `vilmed/` → `./.local/setup-local-db.sh` + импорт.

> Путь document root на сервере уточнить у хостинга.

**В git остаётся только код:** шаблон, altop-компоненты, `init.php`, кастомные модули, страницы сайта.

### `.gitignore`

Исключены из версионирования:
- `upload/*`
- `bitrix/cache/*`, `bitrix/managed_cache/*`, `bitrix/html_pages/*`
- `bitrix/backup/*`, `bitrix/catalog_export/*`
- `bitrix/.settings.php`, `bitrix/php_interface/*` (кроме `init.php`)
- `.htaccess`, `sitemap*.xml`
- логи, архивы (`*.tar`, `*.tar.gz`)

### Последние коммиты (на момент анализа)

- `#163556` — рекомендуемые товары
- `#154419` — element groups, recommended
- `#153401` — popup, сортировка
- `#152943` — flying cart

---

## Nginx / fail2ban (prod s2)

Сервер `217.28.220.186` (s2) выровнен с s3/kosmamed (`155.212.171.103`):

| Параметр | Значение |
|---|---|
| `worker_rlimit_nofile` | `65535` |
| `worker_connections` | `4096` |
| systemd `LimitNOFILE` | `65535` (`/etc/systemd/system/nginx.service.d/override.conf`) |
| rate-limit | `conf.d/00-rate-limit-zone.conf` zone `perip` 50r/s + `fastpanel2-includes/rate-limit.conf` burst 100 |
| fail2ban | jails `sshd` + `nginx-limit-req` (maxretry 25 / 60s, bantime 1h) + `nginx-exploit-scan` + `recidive` |
| SSH (с 2026-11-11) | только ключи: `/etc/ssh/sshd_config.d/00-vm-hardening.conf` ← `tools/server/ssh/` (`PasswordAuthentication no`, `PermitRootLogin prohibit-password`, `LoginGraceTime 20` вместо `0`, `MaxAuthTries 3`, `MaxStartups 30:50:200`). Входов по паролю с 23.10 не было. Backup `sshd_config.bak.20261111` |
| fail2ban SSH (с 2026-11-11) | `/etc/fail2ban/jail.d/zz-vm-sshd.local` ← `tools/server/fail2ban/`: `sshd` aggressive, 3 попытки за час → бан 24 ч; `recidive` 3 бана за сутки → неделя, все порты. `ignoreip`: s2, s3, офис |
| `/.git`, `/.svn`, `/.hg` → `404` для всех сайтов s2 (с 2026-12-23) | `/etc/nginx/fastpanel2-includes/00-block-dotgit.conf` ← `tools/server/nginx/00-block-dotgit.conf`. До этого файл на s2 не стоял: `/.git/HEAD` и `/.git/config` отдавались с кодом 200 |
| Вложенные `.git`/`.svn`/`.hg` и `.env*` → `404` для всех сайтов s2 (с 2026-12-23) | `/etc/nginx/fastpanel2-includes/01-block-hidden.conf` ← `tools/server/nginx/01-block-hidden.conf`. Повод: `crm.prime-ltd.su/.env` отдавался с кодом 200 (там `DATAGON_CLOCK_SYNC_SECRET`, `CI_ENVIRONMENT = development`); вложенные `gipergidroz.su/_repo/.git` и `vilmed.ru/bitrix/modules/yandex.market/.git` закрывал только Apache |
| CRM `crm_prime_lt.rise_notifications`: индекс `vm_created_ts ((TIMESTAMP(created_at)))` (с 2026-12-23) | Подсчёт непрочитанных (`timestamp(created_at) > ...`) перебирал все ~146 тыс. строк, CRM опрашивает его несколько раз в секунду. После индекса — `range` ~30 строк, 0,25 → 0,04 с. Откат: `ALTER TABLE rise_notifications DROP INDEX vm_created_ts` |

Повод: 2026-10-14 nginx workers упёрлись в soft FD=1024 (`Too many open files`), сайты недоступны. Backup на сервере: `/root/nginx-hardening-backup-*`.

`nginx-exploit-scan` (с 2026-11-03, как на s4 `37.46.134.70`): банит по access-логу запросы к `/.git`, `.env`, `wp-login` и известным сканерам. `3` попадания за `10` минут, бан `24` часа, порты 80/443. Логи: `/var/www/*/data/logs/*-frontend.access.log`. Google/Яндекс/Bing в фильтре исключены. `nginx-limit-req` этот перебор не ловит: зона `50 r/s`, а сканер `/.git` шёл около `2 r/s` и в error.log не попадал. Шаблоны: `tools/server/fail2ban/nginx-exploit-scan.conf` (jail) и `tools/server/fail2ban/filter.d/nginx-exploit-scan.conf` (фильтр).

### s3 / kosmamed (`155.212.171.103`, с 2026-11-13)

Повод: 13.11 один IP `185.8.107.245` перебирал `/.git` на argument-uk.ru (~89 тыс. запросов), поднял нагрузку. IP заблокирован в iptables (`rules.v4`).

| Что | Где |
|---|---|
| `/.git`, `/.svn`, `/.hg` → `404` для всех сайтов, запросы пишутся в access log | `/etc/nginx/fastpanel2-includes/00-block-dotgit.conf` ← `tools/server/nginx/00-block-dotgit.conf` |
| fail2ban `sshd` + `recidive` как на s2 | `/etc/fail2ban/jail.d/zz-vm-sshd.local` ← `tools/server/fail2ban/` |
| fail2ban `nginx-exploit-scan` как на s2 | `jail.d/nginx-exploit-scan.conf` + `filter.d/nginx-exploit-scan.conf` |
| SSH только ключи (перекрывает `40-hosting.conf` панели) | `/etc/ssh/sshd_config.d/00-vm-hardening.conf` ← `tools/server/ssh/` |

Проверено: бан по `/.git` (3 запроса → 80/443 закрыты, SSH доступен), `banip`/`unbanip` sshd, вход по ключу, пароль отклоняется. Backup: `/root/fail2ban-backup-*.tgz`, `/root/sshd_config.d.bak.*`.

### VM guard — защита всех сайтов сервера (с 2026-11-11)

Повод: 11.11 две фермы (~22 тыс. домашних IP за рубежом, по 1–2 запроса с адреса, обычные User-Agent браузеров, поддельный реферер, без JavaScript) забили PHP Vilmed. 50 процессов php-cgi и ожидание до часа съели память, сервер зависал 4 раза.

| Что | Где |
|---|---|
| Переменные: `$vm_claims_bot`, `$vm_bot_state` (`verified` / `fake` / `unverified` / `none`), `$vm_search_engine`, `$vm_bare_referer`, `$vm_geo_local`, зоны `vm_unverified_bot`, `vm_backend` | `/etc/nginx/conf.d/01-vm-guard.conf` ← `tools/server/nginx/01-vm-guard.conf` |
| Правила во всех `server { }`: поддельный робот → `444`, реферер ровно `https://сайт` без слеша → `444`, не больше `20` одновременных запросов к PHP на сайт (статика и `/bitrix/admin/` не считаются), непроверенный робот — `10 r/s`, всплеск `30`, сверх — `503` | `/etc/nginx/fastpanel2-includes/vm-guard.conf` ← `tools/server/nginx/vm-guard.conf` |
| Списки адресов | `/etc/nginx/vm-bots/`: `verified.geo`, `fake.geo`, `official.geo` (Google `googlebot.json` + `special-crawlers.json`, Bing `bingbot.json`), `local-country.geo` (DB-IP lite: RU, BY, KZ, KG, AM, UZ, TJ, AZ) |
| Проверка роботов | `/usr/local/sbin/vm-bot-verify.py` ← `tools/server/vm-bot-verify.py`. cron `/etc/cron.d/vm-bot-verify`: раз в минуту новые строки логов, раз в сутки `--refresh-official`, 3-го числа `--refresh-country`. Лог `/var/log/vm-bot-verify.log`, кеш `/var/lib/vm-bots/cache.json` |
| Заголовок для PHP | `/etc/nginx/proxy_params`: `proxy_set_header X-VM-Bot $vm_bot_state;` — капча Vilmed пропускает робота только при `verified` |

Проверка робота: PTR адреса оканчивается на `yandex.ru`, `yandex.net`, `yandex.com`, `googlebot.com`, `google.com`, `googleusercontent.com`, `search.msn.com` или `mail.ru`, и этот PTR указывает обратно на тот же IP. Нет PTR или чужой PTR — подделка, на 7 дней. Ошибка DNS — повтор в следующую минуту. Подтверждение хранится 30 дней. Свои адреса (этот сервер, s3 `155.212.171.103`, офис, `*.prime-ltd.su`) подделкой не считаются. После изменения списков скрипт делает `nginx -t` и reload, при ошибке откатывает списки.

Apache mod_fcgid (`/etc/apache2/mods-available/fcgid.conf`, backup `.bak.20261111`): `FcgidMaxProcessesPerClass 24` (было 50), `FcgidMaxProcesses 64`, `FcgidIOTimeout 600` (было 3600), `FcgidBusyTimeout 660`.

PHP Vilmed: `.user.ini` в корне — `max_execution_time = 60`; `bitrix/admin/.user.ini` (импорт `esol.importxml`, `1c_exchange.php`) и `api/brand/.user.ini` (cron wget) — `600`. Настройка сайта в FastPanel (`max_execution_time=120`) перекрывается `.user.ini`. CLI не затрагивается.

Остальные Bitrix-сайты s2 (fasad36, riester, medplakaty, lormag, gipergidroz) с 2026-11-11 выровнены так же: `tools/server/align-bitrix-timeouts.sh`. Скрипт ставит `.user.ini` 60 в корне и 600 в `bitrix/admin/`, а `location ^~ /bitrix/admin/` с ожиданием 600 s дописывает в `<site>.includes` из `tools/server/nginx/bitrix-admin-timeout.inc`. Публичное ожидание nginx — общие 120 s (`conf.d/99-fastpanel.conf`). У lormag в конфиге сайта было 300 → 120 (БД FastPanel id 13 + live conf). Не трогали: CRM (`crm.prime-ltd.su`, PHP 600), promo, amplipuls (Node), pf.ru.

Конфиг Vilmed хранится в базе FastPanel (`/usr/local/fastpanel2/app/db/fastpanel2.db`, `virtualhost_configuration` id `17`) и при включении сайта пишется заново. 11.11 в нём: убран старый `geo $search_engine` (в нём не было основных сетей Яндекса и Bing); правило «`bot` в User-Agent → 444» больше не режет тех, кто называет себя поисковиком (подделки режет VM guard); в `location /` и `/(category|product|brand)/` — `limit_req zone=vm_unverified_bot` и `proxy_read_timeout 120s`; отдельный `location ^~ /bitrix/admin/` с `proxy_read_timeout 600s`. Backup базы: `/root/fastpanel2.db.bak.20261111-guard`, nginx целиком: `/root/nginx-backup-20261111-guard.tgz`.

Попутно 11.11: включён `sysstat` (история CPU и памяти, `sar`); `fp2-php82-fpm` выключен, пул FastPanel перенесён в `/opt/php82/etc/php-fpm-apps.d/` (две службы делили `fastpanel2-apps.sock` и перезапускались по кругу); работник Supervisor несуществующего сайта Lagerplus перенесён в `/etc/supervisor/conf.d.disabled/`.

## Развёртывание

### Требования

- PHP 7.x+ (на проде указан mod_php5)
- MySQL / MariaDB
- Apache с mod_rewrite
- Расширения PHP: стандартный набор Bitrix

### Локальный MySQL

| | |
|---|---|
| Порт | **3307** (3306 занят almamed) |
| Host в `.settings.php` | `127.0.0.1:3307` |
| User / pass | `vilmed` / `localdev` |
| Database | `vilmed_ru` |
| Datadir | `/opt/homebrew/var/mysql` (MySQL 9.7) |
| Конфиг | `.local/mysql/dev.cnf` |

```bash
./.local/mysql/start.sh     # поднять mysqld на :3307
./.local/use-db-local.sh    # переключить сайт на local :3307
./.local/use-db-remote.sh   # обратно на prod DB
./.local/mysql/stop.sh      # остановить только vilmed-инстанс
```

Не мешает almamed (`:3306`, datadir `mysql@8.0`).

### Локальный dev-сервер

```bash
./start-dev.sh   # nginx + php-fpm 8.2, порт 8082
./stop-dev.sh
```

- URL: **http://localhost:8082/**
- php-fpm: `127.0.0.1:9082` (`/opt/homebrew/opt/php@8.2`)
- БД по умолчанию для dev: **local** `127.0.0.1:3307` / `vilmed` / `localdev` / `vilmed_ru`
- `/upload/` — proxy на `vilmed.ru`, если файла нет локально
- Bitrix 22.x + PHP 8.2 (локальные совместимости):
  - `$GLOBALS += …` → foreach (`tools.php` / `urlrewrite.php` / `404.php`)
  - `admin_list.php` / `admin_ui_list.php`: убран `&$GLOBALS` в `EditAction` (PHP 8.1+ fatal в админке)
  - `vilmed_perf.php`: убран `removeEventHandler` с callback (ждал int-ключ)
  - `sale/.../entity.php`: static-кеш полей по `get_called_class()` (иначе Order/Shipment шарят map)
  - Altop: `GetFrontParametrsValues()` — dual-access (scalar `FrontOption` + multiselect list с ключом `VALUE`); `static` у event-методов; `count($x ?? [])`; скобки у nested ternary
- MySQL 9: `vilmed@127.0.0.1` → `SESSION_VARIABLES_ADMIN` (в `.local/mysql/start.sh`)

### Реестр картинок сайта

| | |
|---|---|
| URL | http://localhost:8082/tools/site-images.php |
| Prod | https://vilmed.ru/tools/site-images.php |
| Файл | `tools/site-images.php` |

Собирает изображения из `b_file` / `upload/`. В таблице:

- где используется (элемент инфоблока, свойство, UF)
- прямая ссылка на файл (всегда `https://vilmed.ru/...`)
- кнопка «Скачать»
- даты создания/изменения (файл + БД)
- экспорт в Excel (`?export=excel`)
- умный поиск по названию товара, артикулу, ID

Доступ: localhost или админ Bitrix.

**Скорость:** remote DB (`217.28.220.186`) → **~30–40 с/страница**. Local DB → **1–3 с**.

```bash
./.local/sync-db-from-prod.sh   # один раз: дамп prod → local (~1 GB, 10–20 мин)
./.local/use-db-local.sh        # быстро (local MySQL)
./.local/use-db-remote.sh       # медленно, но актуальные данные с prod
```

### Боевой сервер

| Параметр | Значение |
|----------|----------|
| IP | `217.28.220.186` |
| Домен | vilmed.ru |
| Document root | `/var/www/vilmed_ru_usr/data/www/vilmed.ru/` |
| Владелец файлов | `vilmed_ru_usr:vilmed_ru_usr` |
| RAM | 11 GiB, **swap 6 GiB** (`/swapfile`, в `/etc/fstab`, с 2026-08-05) |
| MySQL slow.log | `log_queries_not_using_indexes = 0` (с 2026-10-23; было ON → 3–5+ GB/день и CPU). Эталон: `tools/perf/mysql-slowlog.cnf.snippet` |
| Catalog gate | `local/php_interface/include/vm_catalog_gate.php`: прямой заход на `/catalog/?sort\|view\|PAGEN\|q\|section_id` без куки `vm_cg` показывает капчу. Переход со страницы vilmed.ru и поисковые боты проходят без капчи. Nginx `tools/perf/nginx-catalog-gate.inc`: перебор с тремя и более `section_id` закрывается (`444`); реферер `vilmed.ru`, у которого путь без слеша на конце (кроме `.php`/`.html`/`.css`/`.js`/`.json`/`.xml`), закрывается (`444`), но только для запросов к PHP (`$vm_dyn_uri`): шрифты и картинки из CSS приходят с реферером-файлом. GET `/catalog/` и `/product/` с адреса вне России и соседних стран без куки `vm_ok` не запускает PHP: отдаётся короткая страница, кука ставится только скриптом (бот без JS не проходит). Подтверждённые роботы (`$vm_search_engine`, см. «VM guard»), прогрев и все, кто называет себя поисковиком, страницу с кукой не получают. Капча пропускает робота только при `X-VM-Bot: verified`. |
| MySQL buffer pool | **4G** (было 9G → OOM). Правки в **обоих** файлах: `/etc/mysql/conf.d/mysql.cnf` и `/etc/mysql/my.cnf.fastpanel/99-fastpanel.cnf` (FastPanel подключается последним через `!include`) |
| `innodb_log_buffer_size` | **64M** (было 1024M) |

> OOM: MySQL убивался ядром (dmesg), т.к. `innodb_buffer_pool_size=9G` + Redis 2G на 11G RAM. Swap — подушка; buffer pool снижен 2026-08-05. Бэкапы конфигов: `*.bak.YYYYMMDDHHMMSS` рядом с файлами.

### Деплой на prod

**Полный деплой** (рекомендуется — учитывает dirty prod, бэкап `.settings.php`):

```bash
cd /var/www/vilmed_ru_usr/data/www/vilmed.ru
bash /path/to/repo/.local/security-audit/prod-deploy.sh
```

Или вручную:

```bash
cd /var/www/vilmed_ru_usr/data/www/vilmed.ru

cp -a bitrix/.settings.php /root/.settings.php.bak
git fetch origin main && git reset --hard origin/main
cp -a /root/.settings.php.bak bitrix/.settings.php

# Кеш Bitrix (НЕ контент сайта, НЕ upload/)
find bitrix/cache bitrix/managed_cache bitrix/stack_cache bitrix/html_pages \
  -mindepth 1 -delete 2>/dev/null

chown -R vilmed_ru_usr:vilmed_ru_usr .
rm -rf assets
```

| Каталог | Что это | Можно чистить? |
|---------|---------|----------------|
| `bitrix/cache/` | Кеш Bitrix | ✅ да |
| `bitrix/managed_cache/` | Управляемый кеш | ✅ да |
| `bitrix/stack_cache/` | Stack cache | ✅ да |
| `bitrix/html_pages/` | **Композитный HTML-кеш** (страницы пересобираются) | ✅ да |
| `upload/` | Медиа, фото товаров | ❌ **никогда** |
| `assets/` | Был заражён, не Bitrix | ✅ удалить (`rm -rf`) |

Сообщение админки «Идёт удаление файлов кеша… `html_pages/.../product/...`» — **нормально**: это кеш композита, не исходники страниц в git.

> ⚠️ **ВАЖНО: кеш Bitrix хранится в Redis, а не в файлах.**
> `bitrix/.settings.php` → `cache.type = redis` (sid `vilmed_ru`, `127.0.0.1:6379`).
> Поэтому `find bitrix/cache -delete` / очистка `managed_cache`, `stack_cache`, `html_pages`
> **НЕ сбрасывают** managed/component/**composite**-кеш — он весь в Redis.
> Если правки шаблонов/компонентов «не подхватываются» на prod — кеш в Redis не сброшен.
>
> **Сериализатор Redis:** на prod PHP `redis.so` **без** `Redis::SERIALIZER_IGBINARY`.
> В `bitrix/modules/main/lib/data/cacheengineredis.php` должен быть `\Redis::SERIALIZER_PHP`
> (дефолт и ветка `serializer == 2`). Версия с `SERIALIZER_IGBINARY` роняет весь сайт.
> Бэкап на сервере: `cacheengineredis.php.bak.vilmed`.
>
> **Сброс кеша (единственный рабочий способ):**
> ```bash
> redis-cli FLUSHDB    # сессии на файлах (session.save_handler=files) — безопасно
> systemctl reload apache2
> ```
> `tools/perf/prod-deploy.sh` делает это автоматически (`FLUSH_REDIS=1` по умолчанию).
> Composite отдаётся **реальным браузерам** (быстрый TTFB); боты/`curl` получают полную
> регенерацию (TTFB ~2–4 с) — это не показатель скорости для пользователей.
> Проверка применения правок на чистом URL: composite кешируется по URL+query,
> поэтому `?nocache=<ts>` форсирует свежую генерацию в обход composite.
>
> **Админ-панель на витрине:** композит отдаётся до auth; в `html_pages` блок `#bx-panel` пустой.
> Bypass: `include/vilmed_composite_bypass.php` (до Responder) — `ncc` при `back_url_admin`,
> `bitrix_include_areas`, cookie `BITRIX_SM_NCC` / логин без CC. После auth `OnProlog` в
> `bitrix/php_interface/init.php` выставляет `NCC` для админов. Разовый обход: `?ncc=1`.

### Канонический деплой (актуально)

Рабочий скрипт — **`tools/perf/prod-deploy.sh`** (в репозитории, на проде по тому же пути). Делает: бэкап `.settings.php` → `git pull origin main` → восстановление `.settings.php` → `redis-cli FLUSHDB` (кеш Bitrix в Redis) → чистка `bitrix/cache|managed_cache|stack_cache` (кроме `bitrix/cache/css` и `bitrix/cache/js`) → `prod-composite-drop-stale.py` → `apache2ctl configtest && reload` → `chown`.

Сборки `bitrix/cache/css|js` с 2026-11-11 не удаляются: на них ссылаются страницы композита, и без этих файлов анонимный посетитель видел сайт без стилей до перегенерации страницы. `tools/perf/prod-composite-drop-stale.py` удаляет только страницы композита, которые ссылаются на отсутствующие сборки (`--dry-run` — только посчитать). Правки в самом `prod-deploy.sh` начинают действовать со следующего запуска: bash уже прочитал старый файл до `git pull`.

```bash
ssh vilmed 'cd /var/www/vilmed_ru_usr/data/www/vilmed.ru && bash tools/perf/prod-deploy.sh'
```

**Флаги** (env-переменные перед командой):

| Флаг | Действие |
|------|----------|
| `INVALIDATE_HOME=1` | сбросить композит только главной (после правок footer/header/главной) |
| `RUN_WARMUP=1` | полный прогрев композита + sitemap + webp (долго, **не для каждой правки**) |
| `CLEAR_HTML_PAGES=1` | полная очистка `bitrix/html_pages` — ⚠️ **сносит и `.config.php`** (восстановить: см. ниже `composite-restore-config.php`, либо `/bitrix/admin/composite.php` → Сохранить). По умолчанию не использовать. |
| `FLUSH_REDIS=1` | сброс Bitrix-кеша в Redis (**ВКЛ по умолчанию**) |

### SSH

- **Подключаться через alias `ssh vilmed`** (в `~/.ssh/config`). Подключение по IP `root@217.28.220.186` сервер часто рвёт (`Connection closed by … port 22`); частые повторные коннекты тоже троттлятся — между попытками делать паузу 10–20 с.

### nginx и сжатие (gzip + brotli)

На сервере **два** nginx (важно не путать):

| Процесс | Бинарник | Конфиг | Роль |
|---------|----------|--------|------|
| Сайты (80/443) | `/usr/sbin/nginx` | `/etc/nginx/nginx.conf` | **отдаёт vilmed.ru** |
| Панель | `/usr/local/sbin/fastpanel2-nginx` | `/usr/local/fastpanel2-nginx/nginx.conf` | UI FastPanel |

`nginx` в `PATH` и `systemctl reload nginx` — это **сайтовый** `/usr/sbin/nginx`. `nginx.conf` и
`fastpanel2-sites/*/*.conf` **автогенерируются FastPanel** (не править!); кастомные директивы —
в `fastpanel2-sites/<user>/<domain>.includes` (server-контекст, переживает регенерацию).

**Сжатие:** gzip (comp_level 5) + **Brotli** (динамич. модуль, с 2026-06-29). Браузер с
`Accept-Encoding: br` получает brotli (−~11% поверх gzip), остальные — gzip.

- модули: `/usr/lib/nginx/modules/ngx_http_brotli_*.so`
- `load_module`: `/etc/nginx/modules-enabled/50-brotli.conf`
- директивы: в `vilmed.ru.includes` (блок `# >>> VILMED brotli`)
- ⚠️ **при апгрейде пакета nginx модуль надо пересобрать** (`not binary compatible`) —
  скрипты и инструкция: `.local/performance/BROTLI.md`, `build-brotli.sh`, `install-brotli.sh`.

**MySQL slow query log** уже включён (`/var/log/mysql/slow.log`, logrotate 7д). Анализ и находки
(`ORDER BY RAND()` на vilmed) — `.local/performance/SLOW-QUERY-ANALYSIS.md`. `ORDER BY RAND()`
устранён 2026-06-29 (см. «Include-блоки» выше — вариант 1: кешируемый пул + перемешивание в PHP).

### Композит при правках шаблонов карточки/каталога

`FLUSHDB` сбрасывает managed/component-кеш в Redis, но **полностраничный композит** (`bitrix/html_pages/*.html`) — это статические файлы, которые правками **шаблонов** (PHP/CSS/JS) сами не инвалидируются. Чтобы изменения карточки/каталога/шапки гарантированно отобразились, очистить композит, **сохранив** `.config.php` и `.enabled` (правило: их не удалять):

```bash
ssh vilmed 'cd /var/www/vilmed_ru_usr/data/www/vilmed.ru && \
  find bitrix/html_pages -mindepth 1 ! -name ".config.php" ! -name ".enabled" -delete 2>/dev/null; \
  chown -R vilmed_ru_usr:vilmed_ru_usr bitrix/html_pages'
```

> CSS/JS-правки (floating-header, product-lightbox) грузятся как отдельные ассеты и видны сразу; PHP-правки шаблонов попадают в композит — для них и нужна очистка выше.

**Восстановление `.config.php` после `CLEAR_HTML_PAGES`** (правило: файл удалять нельзя). На сервере **CLI `php` = 8.1 и роняет ядро Bitrix** (`$GLOBALS … syntax`), поэтому запускать через PHP версии сайта — `/opt/php74` — с коротким тегом:

```bash
ssh vilmed 'cd /var/www/vilmed_ru_usr/data/www/vilmed.ru && \
  /opt/php74/bin/php -d short_open_tag=On tools/perf/composite-restore-config.php && \
  chown vilmed_ru_usr:vilmed_ru_usr bitrix/html_pages/.config.php'
```

Скрипт делает то же, что админка `composite.php` → «Сохранить» (`Composite\Helper::setOptions()`).

### Дедупликация фото в галерее карточки

Главное фото товара часто **повторно загружено** как первое «доп. фото»: это **разные файлы** (разные `iblock`-пути) с одинаковым содержимым — по URL не отличить, в галерее/лайтбоксе шёл дубль. Отсев в `…/catalog.element/.default/result_modifier.php` (блок `VILMED_MORE_PHOTO_DEDUP`): из `MORE_PHOTO` убираются записи, чей **md5 содержимого файла** совпадает с `DETAIL_PICTURE` (и внутренние повторы). JS-лайтбокс (`product-lightbox.js`) дополнительно схлопывает `resize_cache`-варианты одного файла.

**Проверка прода без правок кода:** `?nocache=<ts>` форсирует свежую генерацию в обход композита; `curl` всегда получает полную регенерацию (TTFB ~2–4 с — это не скорость для реальных браузеров).

**Не используйте `git pull` на prod с локальными правками** — упадёт с merge error. Только `fetch` + `reset --hard origin/main` (или скрипт деплоя, который делает pull в чистом дереве).

**Не используйте `git clean -fd` без бэкапа** — снесёт untracked файлы модулей.

**Не трогается git'ом** (`.gitignore`): `upload/`, `.htaccess`, `bitrix/.settings.php`.

Первый раз на сервере — настроить git remote `git@github.com:bziksv/vilmed.git`, ветка `main`.

### Document root

Корень веб-сервера: `vilmed.ru/`

### Конфигурация (не в git)

| Файл | Назначение |
|------|------------|
| `bitrix/.settings.php` | Параметры подключения к БД, кеш |
| `bitrix/php_interface/dbconn.php` | Legacy-подключение к БД |
| `.htaccess` | Правила Apache (не в git) |

### Cron-задачи

На **prod** (`vilmed_ru_usr`):

```bash
* * * * * /opt/php82/bin/php -f /var/www/vilmed_ru_usr/data/www/vilmed.ru/bitrix/modules/main/tools/cron_events.php >/dev/null 2>&1
```

PHP 8.2 `mail()` пишет To/Subject CRLF, Bitrix — доп. заголовки с LF → Exim `-t` теряет BCC (Planfix). Фикс: `custom_mail()` в `bitrix/php_interface/init.php` (нормализация заголовков в CRLF).

Импорт XML (если используется очередь esol.importxml):

```bash
*/5 * * * * php /path/to/vilmed.ru/bitrix/php_interface/include/esol.importxml/cron_events.php
```

### Бэкап

В корне репозитория есть архив `vilmed.gz` (~11 ГБ) — полный дамп/бэкап сайта.

---

## Логи сервера

Папка `Логи сервера/` (~402 МБ) — **не удалять**, не в git.

Анализ: `.local/logs-analysis/SECURITY-REPORT.md`, база `.local/logs-analysis/vilmed_logs.db`

```bash
python3 .local/logs-analysis/import-logs.py   # переимпорт после новых логов
```

- `vilmed.ru-frontend.access.log*`
- `vilmed.ru-frontend.error.log*`
- `vilmed.ru-backend.access.log*`
- `vilmed.ru-backend.error.log*`

Frontend/backend разделены — вероятно, используется reverse proxy или балансировщик перед Apache/PHP.

---

## Безопасность

**Чеклист и отчёты (актуально):**
- `.local/security-audit/SECURITY-CHECKLIST.md` — общий чеклист (обновляется)
- `.local/security-audit/FILE-AUDIT-REPORT.md` — файловый аудит шеллов
- `.local/logs-analysis/SECURITY-REPORT.md` — анализ access-логов

```bash
python3 .local/security-audit/scan-webroot.py   # пересканировать PHP
```

### Git pull и шеллы на prod

- Файл **был в git** и удалён в коммите → `git pull` **удалит** его на сервере.
- Файл **только на prod** (например `fafd0bfa5cc0.php`) → pull **не тронет** — удалить вручную + `find`.

### Сделано локально (2026-06-22)

- Удалены **83 шелла** `assets/images/*.php` (в т.ч. `accesson.php`)
- `.htaccess` + nginx: **запрет PHP** в `assets/images/`, `upload/`, hex-имена в корне
- Закрыты admin-only: `/double.php`, `/api/brand/`, `/generator-torgovych-predlozheniy/`, `sng.secure/pr.php`
- altop ajax: safe unserialize + sessid (`include/altop_ajax_safe.php`)
- **esol.massedit отключён:** `bitrix/admin/esol_massedit_profile.php` → 403
- Шаблоны prod: `nginx-hardening.conf`, `fail2ban-bitrix-admin.conf`, `ESOL-HARDENING.md`, `prod-cleanup.sh`

### Остаётся на prod

1. `bash .local/security-audit/prod-cleanup.sh …` или ручной `find`
2. Удалить **esol.massedit** — см. `ESOL-HARDENING.md`
3. IP-whitelist `/bitrix/admin/` — `nginx-hardening.conf` §4 (нужны IP)
4. Fail2ban — `fail2ban-bitrix-admin.conf`
5. Смена паролей admin / 2FA
6. `git pull` + повторный `find` после деплоя

---

## Карта зависимостей каталога

```mermaid
flowchart LR
    Import[esol.importxml / 1C] --> IB24[IB 24 Каталог]
    IB24 --> SKU[IB 16 SKU]
    IB24 --> Brand[IB 13 Бренды]
    IB24 --> Reviews[IB 17 Отзывы]
    IB24 --> SEO[IB 23 SEO-фильтры]
    IB24 --> CatalogURL["/catalog/"]
    IB24 --> ProductURL["/product/"]
    IB24 --> JSON["catalog/data.json"]
    Brand --> API["/api/brand/"]
```

---

## Контакты и поддержка

- Сайт: [vilmed.ru](https://vilmed.ru)
- GitHub: [bziksv/vilmed](https://github.com/bziksv/vilmed)
- Боевой сервер: `217.28.220.186`
- Решение ALTOP: модуль `altop.elektroinstrument`, партнёр «altop»

---

*Документация сгенерирована на основе анализа кодовой базы. Дата: 22.06.2025. Обновлено 26.06.2026 (карточка товара, список подкатегорий, нюансы деплоя композита и SSH).*


### PostgreSQL pf: удалённый доступ и веб-интерфейс (2026-11-09)

- PostgreSQL 17 слушает `localhost,217.28.220.186`, порт `5432`.
- `/etc/postgresql/17/main/conf.d/zz-pf-remote.conf` задаёт `listen_addresses`.
- `pg_hba.conf`: локальные правила сохранены; внешние подключения разрешены только `hostssl pf pf_usr 0.0.0.0/0 md5`, остальные внешние подключения отклоняются. Существующий пароль не менялся. В клиентах использовать `sslmode=require`; это шифрует соединение, но не проверяет подлинность сертификата сервера.
- Adminer 6.3.0 скачан с `https://www.adminer.org/latest.php`, установлен в `/usr/share/pf-adminer/index.php` (не в публичном каталоге сайта).
- Адрес: `https://217.28.220.186:8888/adminer/?pgsql=localhost&username=pf_usr&db=pf`. Вход по паролю БД, без автологина. Форма входа Adminer может отвечать HTTP 403 до авторизации — это не ошибка nginx.
- Интеграция: `/usr/local/fastpanel2-nginx/apps/pf-adminer.conf`, штатный PHP-пул `/var/run/fastpanel2-apps.sock`, `pdo_pgsql` уже установлен. Генерируемые файлы FastPanel не менялись.
- Применение: `/usr/local/sbin/fastpanel2-nginx -t && systemctl reload fastpanel2-nginx`; смена listen_addresses требует `pg_ctlcluster 17 main restart`.
- Проверено извне: порт 5432 отвечает на SSLRequest, TLS 1.3; Adminer показывает форму с PostgreSQL, пользователем pf_usr и базой pf. Вход с настоящим паролем пользователя не проверялся, пароль не запрашивался и не менялся.

### Компактная колонка SKU (2026-12-01)
На десктопе карточки с SKU правая колонка занимает 516px (200px тип + 280px цена + 16px зазор + 20px отступ). Остаток ширины получает галерея; правила синхронизированы в floating-header.css и inline #vilmed-product-cols.

### Восстановление Redis-кеша PHP 8.2 (2026-12-05)
На prod redis.so был установлен, но не подключён: Bitrix с cache.type=redis выбирал CacheEngineNone. Добавлен /opt/php82/conf.d/redis.ini (образец tools/server/php82-redis.ini), общий для CLI и CGI PHP 8.2; Apache configtest + graceful reload. Проверено CacheEngineRedis и запись/чтение Unicode через Bitrix Cache API. SERIALIZER_PHP сохранён. FLUSHDB и полный прогрев не требуются. Откат: убрать этот ini и reload Apache; сайт снова останется без компонентного кеша. После обновления пакетов PHP проверять наличие ini и extension_loaded('redis'). Очередь Titlo и cron не изменялись.

### Hermes — исключение fail2ban (2026-12-08)
IP 84.21.167.18 разблокирован после nginx-exploit-scan (перебор CMS admin URL). Постоянное исключение всех четырёх jail на s2: /etc/fail2ban/jail.d/zzzz-hermes-whitelist.local, образец tools/server/fail2ban/zzzz-hermes-whitelist.local. Существующие доверенные IP сохранены; отдельный ignoreip nginx-limit-req также дополнен. Проверены fail2ban-client -t, reload, ignoreip и отсутствие блокирующего правила iptables. HTTP rate limits nginx не отключались.
