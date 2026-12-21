# MCP Plugin (`shd-modules-mcp-plugin`)

Публичный устанавливаемый пакет плагина SHD для Codex Skills и Streamable HTTP MCP-сервера с MCP Apps виджетами.

## Стек и границы
- **Стек:** Node.js/JS (`scripts/`, `web/`), JSON/Markdown (`plugins/`, `contracts/`), PHP (`backend/`)
- **Тип:** Серверный сервис и пакет плагина (`server_service`)
- **Граница владения:** Владеет метаданными плагина, набором навыков Codex, контрактами и генератором MCP Apps виджетов. Бизнес-логика, ACL, OAuth и данные остаются в SHD.

## Структура
- `backend/` — серверная интеграция отдачи ресурсов виджетов.
- `contracts/` — контракты плагина и MCP Apps.
- `plugins/` — описание плагина и навыков (skills).
- `scripts/` — скрипты генерации артефактов виджетов (`generate-widget-artifacts.mjs`).
- `web/` — исходники UI-виджетов.
- `tests/` — проверки пакета и контрактов.

## Локальный запуск и проверка
Генерация runtime-артефактов виджетов:
```sh
node scripts/generate-widget-artifacts.mjs
```
Сборка по `build.sh`; установка в Codex и список виджетов — в [`docs/readme-details.md`](docs/readme-details.md).

## Конфигурация и эксплуатация
- **DEV systemd-юниты:** отдельный юнит не зарегистрирован.
- **Порт (DEV):** нет (подключается через `https://tun.shd.guru/mcp`)
- **Маршруты / операции:** MCP endpoint `https://tun.shd.guru/mcp`, ресурсы `ui://shd/*/v1.html`
- **Ключевые переменные окружения (без значений):** `SHD_PREVIEW_ISOLATED`, `SHD_PREVIEW_HEADLESS_GENERATION`, `SHD_PREVIEW_CONTRACT_SOCKET_KIND`, `SHD_PREVIEW_CONTRACT_SOCKET_EXPECT`

## Документация и контракты
- Правила репозитория: [`AGENTS.md`](AGENTS.md) и `/var/www/admin/AGENTS.md`
- Манифест: [`deploy.manifest.yaml`](deploy.manifest.yaml)
- Подробные инструкции и контракты (перенесены из прежнего README): [`docs/readme-details.md`](docs/readme-details.md)
- Спецификация: `/var/www/admin/docs/technical-specs/audit/time-external-clients/mcp-plugin.md`
