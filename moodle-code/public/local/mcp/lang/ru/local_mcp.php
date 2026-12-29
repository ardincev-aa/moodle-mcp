<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Strings for component 'local_mcp', language 'ru'.
 *
 * @package    local_mcp
 * @copyright  2026 onwards
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['assigncontent_allowfrom'] = 'Начало сдачи: {$a}';
$string['assigncontent_duedate'] = 'Срок сдачи: {$a}';
$string['assigncontent_maxgrade'] = 'Максимальный балл: {$a}';
$string['assigncontent_submissiontypes'] = 'Типы сдачи: {$a}';
$string['categoryerror_accessdenied'] = 'У вас нет прав на управление категориями курсов.';
$string['categoryerror_createfailed'] = 'Не удалось создать категорию курсов. Подробности смотрите в логах сервера.';
$string['categoryerror_db'] = 'При работе с категориями произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['categoryerror_emptyname'] = 'Имя категории не может быть пустым.';
$string['categoryerror_parentnotfound'] = 'Родительская категория с указанным точным именем не найдена.';
$string['contenterror_readfailed'] = 'Не удалось прочитать структуру модулей курса.';
$string['contentwarning_accessdenied'] = 'У вас нет прав на чтение содержимого этого курса.';
$string['contentwarning_cmhidden'] = 'Модуль курса скрыт или недоступен, его содержимое пропущено.';
$string['contentwarning_cmnotfound'] = 'Модуль курса не найден в этом курсе.';
$string['contentwarning_coursenotfound'] = 'Указанный курс не найден или недоступен.';
$string['contentwarning_docxparse'] = 'Не удалось разобрать ресурс DOCX и извлечь его содержимое.';
$string['contentwarning_filemissing'] = 'Не удалось прочитать файл ресурса из файлового хранилища.';
$string['contentwarning_filetoolarge'] = 'Файл ресурса слишком большой для извлечения текста (лимит: 15 МБ).';
$string['contentwarning_pdfempty'] = 'PDF не содержит текстового слоя, извлечь текст невозможно.';
$string['contentwarning_pdftotextfailed'] = 'Извлечение текста из PDF завершилось ненулевым кодом выхода pdftotext.';
$string['contentwarning_pdftotextmissing'] = 'Не удалось прочитать PDF: на сервере не установлен pdftotext.';
$string['contentwarning_unsupportedfile'] = 'Тип файла ресурса не поддерживается для извлечения текста (поддерживаются: .txt, .md, .html, .docx, .pdf).';
$string['contentwarning_unsupportedmod'] = 'У этого типа активности нет читаемого текстового содержимого, поддерживаемого MCP-читателем.';
$string['contentwarning_urlmissing'] = 'У активности url не сохранён внешний URL, читать нечего.';
$string['courseerror_accessdenied'] = 'У вас нет прав на создание или обновление курсов.';
$string['courseerror_categoryinvalid'] = 'Указанная целевая категория курсов не найдена или недоступна.';
$string['courseerror_createfailed'] = 'Не удалось создать курс. Подробности смотрите в логах сервера.';
$string['courseerror_db'] = 'При работе с курсами произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['courseerror_emptyfullname'] = 'Полное название курса не может быть пустым.';
$string['courseerror_emptyshortname'] = 'Короткое имя курса не может быть пустым.';
$string['courseerror_updatefailed'] = 'Не удалось обновить существующий курс. Подробности смотрите в логах сервера.';
$string['createquizerror_courseinvalid'] = 'Указанный курс не найден или недоступен.';
$string['createquizerror_db'] = 'При создании теста произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['createquizerror_emptyname'] = 'Название теста не может быть пустым.';
$string['createquizerror_questionadd'] = 'Не удалось прикрепить вопрос к новому тесту: вопрос больше не существует или не может использоваться в тесте (например, случайный вопрос без содержимого).';
$string['createquizerror_unknown'] = 'Непредвиденная ошибка не позволила создать тест. Подробности смотрите в логах сервера.';
$string['deletecourseinvalid'] = 'Указанный курс не найден или недоступен.';
$string['deletedb'] = 'При чтении секций курса произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['deletesectionfailed'] = 'Не удалось удалить секцию курса, она пропущена. Подробности смотрите в логах сервера.';
$string['domerror'] = 'Не удалось изменить структуру XML-документа.';
$string['findcourseserror_db'] = 'При поиске курсов произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['import_warning_dupnames'] = 'Пропущено вопросов-дублей: {$a->count}. Вопрос с таким же именем уже существует в целевой категории. Существующие вопросы никогда не перезаписываются и не дублируются. Пропущенные имена: {$a->skipped}';
$string['importerror_cannotwritetmp'] = 'Не удалось записать временный XML-файл на сервере.';
$string['importerror_courseinvalid'] = 'Указанный курс не найден или недоступен.';
$string['importerror_db'] = 'Во время импорта произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['importerror_emptyxml'] = 'Переданное XML-содержимое пустое.';
$string['importerror_invalidfile'] = 'Переданное содержимое не является корректным Moodle XML вопросов.';
$string['importerror_nobankfound'] = 'Не удалось создать или найти системный банк вопросов курса.';
$string['importerror_nocategory'] = 'Целевая категория вопросов не найдена и не создана.';
$string['importerror_noquestions'] = 'Нечего импортировать: файл содержит только элементы категорий или пустую секцию quiz.';
$string['pluginname'] = 'Импортёр вопросов MCP';
$string['populateerror_bookchaptersfailed'] = 'Не удалось записать главы книги в созданный экземпляр книги. Подробности смотрите в логах сервера.';
$string['populateerror_bookchapterssyncfailed'] = 'Не удалось синхронизировать главы книги в обновлённом экземпляре книги. Подробности смотрите в логах сервера.';
$string['populateerror_cmidconflict'] = 'Два модуля схемы сопоставились с одним и тем же course module id.';
$string['populateerror_courseinvalid'] = 'Указанный курс не найден или недоступен.';
$string['populateerror_db'] = 'При наполнении курса произошла ошибка базы данных. Подробности смотрите в логах сервера.';
$string['populateerror_dupsection'] = 'Один и тот же номер секции указан в запросе более одного раза.';
$string['populateerror_emptyreplace'] = 'Режим replace с пустым списком секций запрещён.';
$string['populateerror_idnumberdup'] = 'Несколько модулей используют этот idnumber; используется сопоставление по имени.';
$string['populateerror_idnumbertoolong'] = 'Idnumber активности превышает 100 символов и не был применён.';
$string['populateerror_invalidmode'] = 'Неподдерживаемый режим наполнения: допускаются только "replace" и "append".';
$string['populateerror_modcreatefailed'] = 'Не удалось создать модуль активности. Подробности смотрите в логах сервера.';
$string['populateerror_moddeletefailed'] = 'Не удалось удалить существующий модуль из заменяемой секции. Подробности смотрите в логах сервера.';
$string['populateerror_modupdatefailed'] = 'Не удалось обновить существующий модуль активности на месте. Подробности смотрите в логах сервера.';
$string['populateerror_namerequired'] = 'Название модуля активности не может быть пустым.';
$string['populateerror_partial'] = 'Наполнение курса не удалось завершить безопасно. Делегированная транзакция Moodle для этого запроса отменена; файлы, кеш или события вне транзакции могут сохраниться. Предыдущие REST-вызовы того же MCP-цикла не откатываются.';
$string['populateerror_quizattempts'] = 'У теста есть попытки прохождения, поэтому его слоты вопросов не перестраивались; обновлены только настройки теста.';
$string['populateerror_quizcreationfailed'] = 'Не удалось создать тест. Подробности смотрите в логах сервера.';
$string['populateerror_quizupdatefailed'] = 'Не удалось обновить тест на месте. Подробности смотрите в логах сервера.';
$string['populateerror_reorderfailed'] = 'Не удалось изменить порядок модулей в секции.';
$string['populateerror_sectionconflict'] = 'Имя и номер секции не определяют одну уникальную секцию курса.';
$string['populateerror_sectionnotfound'] = 'Запрошенный номер секции не удалось создать в этом курсе; вся запись секции пропущена.';
$string['populateerror_unsupportedmod'] = 'Этот тип активности не поддерживается веб-сервисом наполнения курса (поддерживаются: label, page, book, quiz, resource, url, assign).';
$string['populateerror_urlrequired'] = 'Для активности url обязателен внешний URL, он не может быть пустым.';

$string['privacy:metadata'] = 'Плагин local_mcp не хранит персональные данные в собственных таблицах. Он читает и записывает данные курсов Moodle через веб-сервисы.';
$string['quizshrinkblocked'] = 'Отказ уменьшить тест с {$a->existing} до {$a->incoming} вопроса(ов). Передайте allow_shrink=true, чтобы разрешить это.';
$string['quizstructureblocked'] = 'Структуру теста нельзя безопасно изменить при текущих слотах или данных попыток.';
$string['setupauthorisedlabel'] = 'авторизован: {$a}';
$string['setupcheckrestprotocol'] = 'Протокол REST включён';
$string['setupcheckrolecapabilities'] = 'Права роли (mcp_service)';
$string['setupcheckserviceenabled'] = 'Веб-сервис "mcp" включён';
$string['setupcheckuserandtoken'] = 'Сервисный пользователь и токен';
$string['setupcheckwebservices'] = 'Веб-сервисы включены';
$string['setupcolcheck'] = 'Проверка';
$string['setupcolstatus'] = 'Статус';
$string['setupconfirmrotate'] = 'Перевыпустить существующий токен? Старый токен перестанет работать немедленно.';
$string['setupconfirmsyncrole'] = 'Синхронизировать права роли mcp_service? Лишние права роли будут удалены.';
$string['setupcreated'] = ' (создан)';
$string['setupdiagnostics'] = 'Диагностика настройки';
$string['setupenvblock'] = 'Скопируйте эти значения в файл .env MCP-сервера (токен показывается только один раз):';
$string['setupiprestrictioninvalid'] = 'Недопустимое ограничение по IP';
$string['setupiprestrictionlabel'] = 'Ограничение по IP (необязательно)';
$string['setuppagetitle'] = 'Настройка сервисного аккаунта MCP';
$string['setupprovisionbutton'] = 'Включить веб-сервисы и создать сервисного пользователя';
$string['setupprovisioned'] = 'Сервисный пользователь создан: {$a}';
$string['setuproleextras'] = 'Лишние права: {$a}';
$string['setuprolesynced'] = 'Права роли синхронизированы.';
$string['setuprotatetoken'] = 'Перевыпустить существующий токен';
$string['setupservicetokenintro'] = 'Токен ниже показывается только один раз. Сохраните его в файл .env MCP-сервера и никогда не коммитьте в репозиторий.';
$string['setupstatuserror'] = 'ОШИБКА';
$string['setupstatusok'] = 'ОК';
$string['setupstatuswarning'] = 'ПРЕДУПРЕЖДЕНИЕ';
$string['setupsyncrole'] = 'Синхронизировать права роли mcp_service';
$string['setuptokenrotated'] = ', токен перевыпущен';
$string['setupunknownaction'] = 'Неизвестное действие.';
$string['setupuseridlabel'] = 'id пользователя: {$a}';
$string['setupusernamelabel'] = 'Имя сервисного пользователя';
$string['setupusernotfound'] = 'пользователь: не найден';
$string['setupvalidtokenlabel'] = 'действительный токен: {$a}';
$string['setupwsenabled'] = 'Настройки веб-сервисов применены.';
$string['structureerror_courseinvalid'] = 'Указанный курс не найден или недоступен.';
$string['structureerror_readfailed'] = 'Не удалось прочитать структуру курса.';
$string['structureerroraccessdenied'] = 'У вас нет прав на просмотр структуры этого курса.';
$string['updatemoderror_unsupported'] = 'Этот тип активности не поддерживается веб-сервисом обновления модуля (поддерживаются: label, page, book, resource, url).';
$string['updatemodnotfound'] = 'Модуль курса не найден или не может быть обновлён.';
$string['uploaderror_draftsavefailed'] = 'Не удалось сохранить файл в draft-область. Подробности смотрите в логах сервера.';
$string['uploaderror_emptyname'] = 'Имя файла не может быть пустым.';
$string['uploaderror_filetoolarge'] = 'Переданный файл слишком большой (лимит: 15 МБ).';
$string['uploaderror_invalidbase64'] = 'Переданное содержимое файла не является корректными данными base64.';
