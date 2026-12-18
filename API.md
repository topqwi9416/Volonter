# REST API «ДоброДел»

Формат — JSON (UTF-8). Базовый адрес зависит от того, куда положен проект, например:

```
http://localhost/volunteer/api
```

Адреса работают в двух видах: `/api/events` (нужен mod_rewrite, файл `api/.htaccess`)
и `/api/index.php/events` (работает всегда).

## Установка
Если база уже была импортирована раньше, выполните в phpMyAdmin `api_patch.sql`
(добавляет таблицу токенов). При новом импорте `volunteer.sql` она уже есть.

## Формат ответов
Успех: `{ "data": ..., "meta": { "page", "per_page", "total", "pages" } }` (`meta` — только у списков).
Удаление и выход: `204 No Content` без тела.

Ошибка:
```json
{ "error": { "code": "validation_failed", "message": "Данные не прошли проверку.",
             "fields": { "stars": "Целое число от 1 до 5." } } }
```

| HTTP | Когда |
|------|-------|
| 400 | Некорректный JSON |
| 401 | Нет токена, он просрочен или логин/пароль неверны |
| 403 | Нет прав (метод волонтёра под админом и наоборот) |
| 404 | Не найдено |
| 409 | Конфликт: уже откликался, нет мест, мероприятие прошло и т. п. |
| 422 | Ошибки валидации (`fields`) |

## Авторизация
Войдите через `POST /auth/login`, полученный токен передавайте в заголовке
`Authorization: Bearer <token>`. Токен живёт 30 дней, в БД хранится только его хеш.

## Методы

### Без токена
| Метод | Адрес | Описание |
|-------|-------|----------|
| GET  | `/categories` | Направления |
| GET  | `/statuses` | Статусы заявок |
| POST | `/auth/register` | Регистрация: `login, password, fio, phone, email` → токен |
| POST | `/auth/login` | Вход: `login, password` → токен |
| GET  | `/events` | Предстоящие мероприятия. Параметры: `q, category, city, past=1, page, per_page` |
| GET  | `/events/{id}` | Мероприятие с описанием, рейтингом и отзывами |

### Волонтёр (нужен токен)
| Метод | Адрес | Описание |
|-------|-------|----------|
| GET    | `/me` | Текущий пользователь |
| POST   | `/auth/logout` | Выход (токен аннулируется) |
| POST   | `/events/{id}/apply` | Отклик: `message` (необязательно, до 255 символов) |
| GET    | `/applications` | Мои заявки. Параметры: `status, page, per_page` |
| DELETE | `/applications/{id}` | Отменить заявку (только со статусом «Новая») |
| POST   | `/applications/{id}/review` | Отзыв: `stars` (1–5), `comment` (3–255). Только после статуса «Участие завершено» |

### Администратор (нужен токен администратора)
| Метод | Адрес | Описание |
|-------|-------|----------|
| GET    | `/admin/stats` | Статистика |
| GET    | `/admin/applications` | Все заявки. Параметры: `status, event_id, page, per_page` |
| PATCH  | `/admin/applications/{id}` | Сменить статус: `status_id` |
| DELETE | `/admin/applications/{id}` | Удалить заявку (вместе с отзывом) |
| POST   | `/admin/events` | Создать: `title, description, category_id, city, address, date (ГГГГ-ММ-ДД), time (ЧЧ:ММ), places` |
| PUT / PATCH | `/admin/events/{id}` | Изменить (можно слать только изменяемые поля) |
| DELETE | `/admin/events/{id}` | Удалить мероприятие (заявки и отзывы удаляются каскадом) |

## Правила (те же, что на сайте)
- Места занимают заявки «Новая», «Одобрена», «Участие завершено». «Отклонена» место освобождает.
- Один волонтёр — одна заявка на мероприятие. На прошедшее мероприятие откликнуться нельзя.
- Администратор не может откликаться на мероприятия.
- Если к заявке есть отзыв, её статус менять нельзя.
- Нельзя поставить мероприятию мест меньше, чем уже занято.

## Примеры (curl)
```bash
API=http://localhost/volunteer/api/index.php

# Каталог: поиск по слову, направление 2, вторая страница
curl "$API/events?q=парк&category=2&page=1&per_page=5"

# Вход
curl -X POST "$API/auth/login" -H "Content-Type: application/json" \
     -d '{"login":"User","password":"12345"}'
# -> {"data":{"token":"3f9c...","token_type":"Bearer","expires_at":"...","user":{...}}}

TOKEN=3f9c...   # подставьте свой

# Отклик на мероприятие №2
curl -X POST "$API/events/2/apply" -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" -d '{"message":"Хочу помочь"}'

# Мои заявки
curl "$API/applications" -H "Authorization: Bearer $TOKEN"

# Отзыв на завершённую заявку №1
curl -X POST "$API/applications/1/review" -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" -d '{"stars":5,"comment":"Всё отлично!"}'

# Администратор: вход Admin / 123456, затем одобрить заявку №4
curl -X PATCH "$API/admin/applications/4" -H "Authorization: Bearer $ADMIN_TOKEN" \
     -H "Content-Type: application/json" -d '{"status_id":2}'

# Администратор: новое мероприятие
curl -X POST "$API/admin/events" -H "Authorization: Bearer $ADMIN_TOKEN" \
     -H "Content-Type: application/json" \
     -d '{"title":"Помощь в библиотеке","description":"Разбираем и расставляем книги.","category_id":4,
          "city":"Москва","address":"Библиотека №5, ул. Мира, 7","date":"2027-04-10","time":"11:00","places":8}'
```
