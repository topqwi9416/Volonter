-- ============================================================================
--  БД «ДоброДел» — портал волонтёрских мероприятий
--  MySQL 8 / MariaDB 10.4+, phpMyAdmin → «Импорт»
--
--  ВНИМАНИЕ: файл пересоздаёт базу `volunteer` с нуля.
--
--  Тестовые учётки:
--    Admin  / 123456     (администратор)
--    User   / 12345      (волонтёр)
--    Testik / 12345678   (волонтёр)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE DATABASE IF NOT EXISTS `volunteer`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `volunteer`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `api_tokens`;
DROP TABLE IF EXISTS `reviews`;
DROP TABLE IF EXISTS `applications`;
DROP TABLE IF EXISTS `events`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `statuses`;
DROP TABLE IF EXISTS `roles`;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------- справочники ----------------------------------
CREATE TABLE `roles` (
  `id_role`   TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name_role` VARCHAR(30)      NOT NULL,
  PRIMARY KEY (`id_role`),
  UNIQUE KEY `uq_roles_name` (`name_role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `statuses` (
  `id_status`   TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name_status` VARCHAR(30)      NOT NULL,
  PRIMARY KEY (`id_status`),
  UNIQUE KEY `uq_statuses_name` (`name_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `categories` (
  `id_category`   TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name_category` VARCHAR(50)      NOT NULL,
  `icon`          VARCHAR(10)      NOT NULL DEFAULT '❤',
  PRIMARY KEY (`id_category`),
  UNIQUE KEY `uq_categories_name` (`name_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- пользователи ---------------------------------
CREATE TABLE `users` (
  `id_user`    INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `login`      VARCHAR(50)      NOT NULL,
  `password`   VARCHAR(255)     NOT NULL,
  `fio`        VARCHAR(255)     NOT NULL,
  `phone`      VARCHAR(15)      NOT NULL,
  `email`      VARCHAR(255)     NOT NULL,
  `role_id`    TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `created_at` TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_user`),
  UNIQUE KEY `uq_users_login` (`login`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role` (`role_id`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id_role`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- мероприятия ----------------------------------
CREATE TABLE `events` (
  `id_event`    INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  `title`       VARCHAR(120)      NOT NULL,
  `description` TEXT              NOT NULL,
  `category_id` TINYINT UNSIGNED  NOT NULL,
  `city`        VARCHAR(60)       NOT NULL,
  `address`     VARCHAR(150)      NOT NULL,
  `event_date`  DATE              NOT NULL,
  `event_time`  TIME              NOT NULL,
  `places`      SMALLINT UNSIGNED NOT NULL,
  `created_at`  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_event`),
  KEY `idx_events_category` (`category_id`),
  KEY `idx_events_date` (`event_date`),
  KEY `idx_events_city` (`city`),
  CONSTRAINT `fk_events_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id_category`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `chk_events_places` CHECK (`places` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- заявки на участие ----------------------------
-- Один человек — одна заявка на одно мероприятие (UNIQUE user_id + event_id).
-- Удаление мероприятия удаляет его заявки, удаление заявки — её отзыв.
CREATE TABLE `applications` (
  `id_application` INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `user_id`        INT UNSIGNED     NOT NULL,
  `event_id`       INT UNSIGNED     NOT NULL,
  `status_id`      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `message`        VARCHAR(255)     NULL,
  `created_at`     TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_application`),
  UNIQUE KEY `uq_applications_user_event` (`user_id`, `event_id`),
  KEY `idx_applications_event` (`event_id`),
  KEY `idx_applications_status` (`status_id`),
  CONSTRAINT `fk_applications_user`   FOREIGN KEY (`user_id`)   REFERENCES `users`    (`id_user`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_applications_event`  FOREIGN KEY (`event_id`)  REFERENCES `events`   (`id_event`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_applications_status` FOREIGN KEY (`status_id`) REFERENCES `statuses` (`id_status`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- отзывы ---------------------------------------
CREATE TABLE `reviews` (
  `id_review`      INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `application_id` INT UNSIGNED     NOT NULL,
  `comment`        VARCHAR(255)     NOT NULL,
  `stars`          TINYINT UNSIGNED NOT NULL,
  `created_at`     TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_review`),
  UNIQUE KEY `uq_reviews_application` (`application_id`),
  CONSTRAINT `fk_reviews_application` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id_application`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `chk_reviews_stars` CHECK (`stars` BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- токены API -----------------------------------
-- В БД хранится только SHA-256 от токена, сам токен выдаётся один раз при входе.
CREATE TABLE `api_tokens` (
  `id_token`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64)     NOT NULL,
  `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id_token`),
  UNIQUE KEY `uq_api_tokens_hash` (`token_hash`),
  KEY `idx_api_tokens_user` (`user_id`),
  CONSTRAINT `fk_api_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id_user`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================== ДАННЫЕ ======================================
INSERT INTO `roles` VALUES (1, 'Администратор'), (2, 'Волонтёр');

INSERT INTO `statuses` VALUES
(1, 'Новая'), (2, 'Одобрена'), (3, 'Отклонена'), (4, 'Участие завершено');

INSERT INTO `categories` VALUES
(1, 'Помощь животным',    '🐾'),
(2, 'Экология',           '🌱'),
(3, 'Помощь пожилым',     '🧓'),
(4, 'Дети и образование', '📚'),
(5, 'Спорт и события',    '🏃'),
(6, 'Социальная помощь',  '🤝');

-- Пароли в MD5 (при первом входе сайт заменит их на безопасный хеш)
INSERT INTO `users` (`id_user`,`login`,`password`,`fio`,`phone`,`email`,`role_id`) VALUES
(1, 'Admin',  'e10adc3949ba59abbe56e057f20f883e', 'Админов Админ Админович',  '8(901)152-83-16', 'admin@example.com',  1),
(2, 'User',   '827ccb0eea8a706c4c34a16891f84e7b', 'Тестов Тест Тестович',     '8(963)183-83-12', 'user@example.com',   2),
(3, 'Testik', '25d55ad283aa400af464c76d713c07ad', 'Салыкин Дмитрий Сергеевич','8(952)244-52-42', 'salykin@example.com',2);

INSERT INTO `events` (`id_event`,`title`,`description`,`category_id`,`city`,`address`,`event_date`,`event_time`,`places`) VALUES
(1, 'Выгул и кормление собак в приюте',
 'Приют «Верный друг» ищет помощников: нужно покормить собак, убрать вольеры и погулять с теми, кто давно ждёт хозяина. Опыт не нужен — всему научим на месте. Возьмите удобную одежду, которую не жалко испачкать.',
 1, 'Москва', 'Приют «Верный друг», ул. Лесная, 12', '2027-01-17', '11:00:00', 15),
(2, 'Зимний субботник в городском парке',
 'Вместе очистим аллеи и детскую площадку, развесим кормушки для птиц и соберём мусор после праздников. Перчатки, мешки и горячий чай для всех участников обеспечиваем мы.',
 2, 'Москва', 'Парк Победы, главный вход', '2027-01-24', '10:00:00', 40),
(3, 'Чаепитие и помощь в доме ветеранов',
 'Проведём день с жителями дома ветеранов: поможем с мелкими бытовыми делами, почитаем вслух, сыграем в шахматы и просто поговорим. Для многих это единственный гость за неделю.',
 3, 'Санкт-Петербург', 'Дом ветеранов, Невский пр., 45', '2027-01-30', '14:00:00', 12),
(4, 'Квест для ребят из детского дома',
 'Организуем весёлый квест с заданиями и призами. Нужны ведущие станций, фотографы и те, кто умеет заразить детей энтузиазмом. Подготовка и инструктаж за час до начала.',
 4, 'Казань', 'Детский дом №3, ул. Школьная, 8', '2027-02-07', '12:00:00', 20),
(5, 'Забег добра: помощь на городском марафоне',
 'Будем встречать бегунов на пунктах питания, раздавать воду и номера, поддерживать участников на трассе. Вся выручка с регистрационных взносов пойдёт на лечение детей.',
 5, 'Москва', 'Лужники, вход №4', '2027-02-14', '09:00:00', 30),
(6, 'Сбор и сортировка тёплых вещей',
 'Принимаем, сортируем и упаковываем зимнюю одежду для нуждающихся семей. Работа в тёплом помещении, подходит тем, кто хочет помогать без выезда на улицу.',
 6, 'Санкт-Петербург', 'Склад «Тёплый шаг», ул. Заводская, 3', '2027-02-21', '10:00:00', 25),
(7, 'Онлайн-уроки программирования для школьников',
 'Проведите для подростков вводное занятие по программированию в формате видеозвонка. Методические материалы и презентации подготовим. Подойдут студенты и специалисты в любой сфере IT.',
 4, 'Онлайн', 'Видеоконференция (ссылку пришлём после одобрения)', '2027-03-05', '18:00:00', 10),
(8, 'Акция «Чистый берег»',
 'Очистим набережную от мусора, рассортируем отходы для переработки и высадим кустарники. Инвентарь и обед предоставляются, приходите с хорошим настроением.',
 2, 'Казань', 'Набережная Казанки, у Миллениум-парка', '2027-03-14', '10:00:00', 35),
(9, 'Осенняя уборка сквера',
 'Уборка опавшей листвы и подготовка клумб к зиме. Мероприятие прошло.',
 2, 'Москва', 'Сквер на ул. Садовой', '2026-09-13', '10:00:00', 30),
(10, 'Помощь в кошачьем приюте',
 'Игры с котятами, уборка и помощь с фотосъёмкой для объявлений. Мероприятие прошло.',
 1, 'Москва', 'Приют «Мурлыка», ул. Тихая, 5', '2026-09-27', '12:00:00', 10);

INSERT INTO `applications` (`id_application`,`user_id`,`event_id`,`status_id`,`message`) VALUES
(1, 2, 9,  4, 'Люблю работать на свежем воздухе'),
(2, 2, 10, 4, NULL),
(3, 2, 1,  2, 'Давно хочу помогать животным'),
(4, 3, 2,  1, NULL),
(5, 3, 9,  4, 'Пойду с другом'),
(6, 3, 3,  3, NULL);

INSERT INTO `reviews` (`id_review`,`application_id`,`comment`,`stars`) VALUES
(1, 1, 'Отличная организация, было очень приятно поработать в команде!', 5),
(2, 2, 'Тепло и душевно, котята — прелесть. Обязательно приду ещё.',  5),
(3, 5, 'Хороший субботник, жаль, что не хватило перчаток.',            4);
