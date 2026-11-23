# AI Chat App Backend

Laravel REST API for the AI Chat App. It provides authentication, profile management, conversation history, message generation through OpenRouter, and a manually configured model list. The frontend is a separate Vue.js application.

## Features

- Registration, login, logout, password change, email verification, and password reset endpoints
- Authenticated profile updates and profile-picture upload/removal
- Conversation creation, recent-history listing, retrieval, and deletion
- Message sending to OpenRouter, with model selection per message
- Clearing a conversation's messages without deleting the conversation
- Soft deletion of users, conversations, and messages
- MySQL migrations and API feature tests

## Requirements

- PHP 8.2 or newer
- Composer
- MySQL
- A Laravel-compatible PHP environment with the extensions required by Laravel
- An OpenRouter API key for AI message generation

## Local setup

From the repository root:

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Create a MySQL database, then configure the following values in `.env`:

```dotenv
APP_URL=http://localhost:8000
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=aichatapp
DB_USERNAME=root
DB_PASSWORD=
OPENROUTER_API_KEY=your-openrouter-api-key
```

Use your own database credentials and keep `.env` private. Never commit the OpenRouter key. `DB_CONNECTION=mysql` selects MySQL; `config/database.php` still contains a legacy MongoDB connection, but the application's migrations and current database setup use MySQL.

Run database migrations and enable public profile-picture URLs:

```powershell
php artisan config:clear
php artisan migrate
php artisan storage:link
```

Start the API:

```powershell
php artisan serve
```

By default, the API is available at `http://127.0.0.1:8000`. To let other devices on your local network reach it, use:

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Set `APP_URL` to the backend's reachable address when generating public URLs, such as profile-picture URLs. Set the frontend's API base URL to the backend address plus `/api`, for example `http://127.0.0.1:8000/api`. For access outside your local network, deploy the API to a public HTTPS host or use an appropriately secured VPN.

### Queue and email

Password-reset email delivery uses a queued job. Configure a working mail transport in `.env` and run a queue worker while developing:

```powershell
php artisan queue:work
```

Do not put mail credentials or OpenRouter credentials in frontend environment variables.

## API conventions

The Laravel API prefix is `/api`; there is currently no `/v1` prefix. Unless noted otherwise, protected endpoints require:

```http
Accept: application/json
Authorization: Bearer <user-token>
```

Use the plain `token` returned by login as the Bearer token. The API uses a JSON response envelope similar to:

```json
{
  "success": true,
  "message": "Request was successful.",
  "data": {}
}
```

Validation errors return HTTP `422`. Requests that access another user's conversation are scoped to the authenticated user.

## Authentication endpoints

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `POST` | `/api/auth/register` | Register a user |
| `POST` | `/api/auth/login` | Sign in and receive a token |
| `GET` | `/api/auth/verify/{token}` | Verify an email address |
| `POST` | `/api/forgetpassword` | Request a password-reset email |
| `POST` | `/api/forgetpassword/{token}` | Reset password using the reset token |
| `GET` | `/api/auth/me` | Get the authenticated user |
| `POST` | `/api/auth/logout` | Revoke the current login |
| `POST` | `/api/change-password` | Change password while signed in |

Registration example:

```json
{
  "name": "Alex User",
  "email": "alex@example.com",
  "password": "StrongPass123!",
  "password_confirmation": "StrongPass123!"
}
```

Login example:

```json
{
  "email": "alex@example.com",
  "password": "StrongPass123!",
  "is_remember": false
}
```

When `is_remember` is `false`, use the returned `token` as a Bearer token. When remember login is requested, the response instead provides a `remembertoken`; send it using the `X-Remember-Token` header.

## Conversation and message endpoints

All endpoints below require authentication.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/api/conversations?page=1` | List the authenticated user's recent conversations (20 per page) |
| `POST` | `/api/conversations` | Create an empty conversation |
| `GET` | `/api/conversations/{conversationId}` | Retrieve a conversation and its visible messages |
| `DELETE` | `/api/conversations/{conversationId}` | Soft-delete a conversation and its visible messages |
| `POST` | `/api/conversations/{conversationId}/messages` | Send a message to the selected model and save the response |
| `DELETE` | `/api/conversations/{conversationId}/messages` | Soft-delete all visible messages and keep the conversation |

Create a conversation with an empty JSON body:

```json
{}
```

Send a message with a model ID returned by `GET /api/models`:

```json
{
  "content": "Explain how Laravel migrations work.",
  "model_id": "inclusionai/ling-3.2-flash:free"
}
```

Model selection is per message; conversations do not have a default model. A conversation's title is generated from its first successful user message. Soft-deleted rows remain in the database but are excluded from normal API responses.

## Models endpoint and OpenRouter configuration

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/api/models` | List configured models currently available for text chat |

Manage the allowed model IDs in `config/openrouter.php`:

```php
'models' => [
    'inclusionai/ling-3.2-flash:free',
    'provider/another-model:free',
],
```

Use exact IDs from OpenRouter. The endpoint only returns configured IDs that OpenRouter currently lists as compatible text-chat models. `OPENROUTER_API_KEY` belongs in the backend `.env`; never expose it to the browser.

## Profile endpoints

All endpoints below require authentication.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/api/profile` | Retrieve the user's profile |
| `PATCH` | `/api/profile` | Update the user's name and/or email |
| `POST` | `/api/profile/picture` | Upload or replace the profile picture |
| `DELETE` | `/api/profile/picture` | Remove the profile picture |
| `DELETE` | `/api/profile` | Soft-delete the account; requires `current_password` |

Update profile JSON example:

```json
{
  "name": "Alex User",
  "email": "alex@example.com"
}
```

For picture upload, send `multipart/form-data` with a file field named `profile_picture`. Supported formats are JPG, JPEG, PNG, and WebP; maximum size is 5 MB. Do not manually set the multipart `Content-Type` in browser code—allow the browser to set its boundary. The response includes `profile_picture_url`.

Change-password JSON example:

```json
{
  "old_password": "CurrentPass123!",
  "new_password": "NewStrongPass456!",
  "new_password_confirmation": "NewStrongPass456!"
}
```

## Library and projects

The Library stores user-owned text items and uploaded files. Files are stored on Laravel's private local disk, not in the public web directory. The download endpoint checks ownership and requires authentication.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/api/library/items` | List the user's items; optional `type` and `project_id` filters |
| `POST` | `/api/library/items` | Create a text item or upload a file |
| `GET` | `/api/library/items/{itemId}` | Retrieve an item and its file metadata |
| `GET` | `/api/library/items/{itemId}/file` | Download an owned file item |
| `PATCH` | `/api/library/items/{itemId}` | Update item details |
| `DELETE` | `/api/library/items/{itemId}` | Soft-delete an item |

To upload a file, send `multipart/form-data` to `POST /api/library/items` with:

- `type`: `file`
- `file`: the selected file (maximum 10 MB)
- `title`: optional; defaults to the original filename
- `project_id` and `source_conversation_id`: optional IDs owned by the authenticated user

The response includes the original filename, MIME type, size, and a relative `download_url`. Call that URL with the same Bearer token to download the file. Deleting the library item hides it from regular API results; its database row and private file are retained. Uploaded Library files are stored for later access; they are not automatically attached to OpenRouter messages.

Project endpoints:

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/api/projects` | List projects; use `?archived=true` for archived projects |
| `POST` | `/api/projects` | Create a project |
| `GET` | `/api/projects/{projectId}` | Retrieve a project |
| `PATCH` | `/api/projects/{projectId}` | Update a project or archive state |
| `DELETE` | `/api/projects/{projectId}` | Soft-delete a project |
| `GET` | `/api/projects/{projectId}/conversations` | List conversations in a project |
| `POST` | `/api/projects/{projectId}/conversations/{conversationId}` | Add an owned conversation to a project |
| `DELETE` | `/api/projects/{projectId}/conversations/{conversationId}` | Remove a conversation from a project |

## Tests

Run the test suite with:

```powershell
php artisan test
```

Focused API tests can be run with:

```powershell
php artisan test --filter=ConversationApiTest
php artisan test --filter=OpenRouterModelApiTest
php artisan test --filter=ProfileApiTest
php artisan test --filter=LibraryFileApiTest
```

Tests use isolated test configuration; they do not validate connectivity to a production MySQL server or live OpenRouter account.

## Security and deployment notes

- `.env` contains secrets and must not be committed.
- Keep `APP_DEBUG=false` in production.
- Serve production traffic over HTTPS.
- Configure the deployed frontend origin in Laravel's CORS settings.
- Ensure the web server can write to `storage` and `bootstrap/cache`.
- Run migrations during deployment and run a queue worker for queued mail.
- Configure `APP_URL` to the public backend URL so generated asset URLs are reachable by clients.
