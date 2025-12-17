# OpenAI API Cost Monitor

Monitor and control OpenAI API usage and costs at the organization level. This tool runs as a cron job every 5 minutes, tracking spending and sending alerts to Telegram when budgets are exceeded.

## Features

- **Cost Tracking:** Monitor API usage and spending across projects
- **Budget Alerts:** Configurable, threshold-based notifications
- **Automated Protection:** Auto-removes API keys when budgets are exceeded
- **Telegram Integration:** Alerts via Telegram with interactive buttons
- **Polling Mode:** No webhook required - uses Telegram polling for button callbacks

## Quick Start

### 1. Configure Environment

Copy the example environment file and fill in your credentials:

```bash
cp app/.env.example app/.env
```

Edit `app/.env`:

```env
OPENAI_ADMIN_KEY=sk-admin-xxx      # OpenAI Admin API key
TELEGRAM_KEY=123456:ABC...         # Telegram Bot token
TELEGRAM_GROUP_ID=-123456789       # Telegram group/chat ID
```

### 2. Configure Projects

Copy the example configuration file and customize it with your OpenAI projects:

```bash
cp app/configs.example.yml app/configs.yml
```

Edit `app/configs.yml` to add your OpenAI projects:

```yaml
proj_XXXXXX:
  name: Project Name
  budget: 100
```

> **Note:** Ensure `app/configs.yml` exists before running the monitor. The application will fail if this file is missing.

### 3. Run with Docker

```bash
docker compose up -d --build
```

The monitor will run every 5 minutes via cron.

### Manual Test

```bash
docker exec openai_monitor php /var/www/html/index.php
```

## How It Works

### Cost Monitoring

The tool fetches organization costs from the OpenAI API with the following parameters:

| Parameter     | Value                              |
|:-------------:|:-----------------------------------|
| `group_by`       | project_id                                |
| `bucket_width`       | 1d                                |
| `limit`       | 31                                |
| `start_time`  | First day of current month (UTC)   |
| `project_ids` | Configured in `configs.yml`        |

The `amount.value` from the API response is compared to budgets defined in `configs.yml`.

The cost data for each project is accumulated from the start of the current month to the current date and compared against the budget defined in `configs.yml`.

### Alert Thresholds

| Threshold | Action                                                                 |
|:---------:|:-----------------------------------------------------------------------|
| **80%**   | ⚠️ Warning alert                                                       |
| **100%**  | 🔴 Critical alert                                                      |
| **120%**  | 🚨 Emergency alert + "Confirm Remove All API Keys" button for project |
| **150%**  | 🛑 Emergency alert + automatic API key removal for project            |

## OpenAI API Endpoints

### Get Organization Costs

```
GET https://api.openai.com/v1/organization/costs
```

**Parameters:**

| Parameter     | Type    | Description                            |
|:--------------|:--------|:---------------------------------------|
| `start_time`  | integer | **Required.** Unix timestamp (seconds) |
| `end_time`    | integer | Optional. Unix timestamp (seconds)     |
| `bucket_width`| string  | Only `1d` supported (default: `1d`)    |
| `group_by`    | array   | `project_id`, `line_item` or both      |
| `project_ids` | array   | Filter by project IDs                  |
| `limit`       | integer | 1-180, default: 7                      |

**Sample Response:**

```json
{
    "object": "page",
    "data": [
        {
            "object": "bucket",
            "start_time": 1764547200,
            "end_time": 1764633600,
            "results": [
                {
                    "object": "organization.costs.result",
                    "amount": {
                        "value": 6.168895,
                        "currency": "usd"
                    },
                    "line_item": null,
                    "project_id": "proj_abc",
                    "project_name": "Default Project",
                    "organization_id": "org-xxx",
                    "organization_name": "My Org"
                }
            ]
        }
    ],
    "has_more": false,
    "next_page": null
}
```

### List Project API Keys

```
GET https://api.openai.com/v1/organization/projects/{project_id}/api_keys
```

**Sample Response:**

```json
{
    "object": "list",
    "data": [
        {
            "object": "organization.project.api_key",
            "id": "key_abc",
            "redacted_value": "sk-abc...def",
            "name": "My API Key",
            "created_at": 1711471533,
            "last_used_at": 1711471534,
            "owner": {
                "type": "user",
                "user": {
                    "object": "organization.project.user",
                    "id": "user_abc",
                    "name": "First Last",
                    "email": "user@example.com",
                    "role": "owner",
                    "added_at": 1711471533
                }
            }
        }
    ],
    "first_id": "key_abc",
    "last_id": "key_xyz",
    "has_more": false
}
```

### Delete API Key

```
DELETE https://api.openai.com/v1/organization/projects/{project_id}/api_keys/{key_id}
```

**Sample Response:**

```json
{
    "object": "organization.project.api_key.deleted",
    "id": "key_abc",
    "deleted": true
}
```

## Project Structure

```
├── app/
│   ├── index.php           # Main monitoring script
│   ├── configs.yml         # Project budgets configuration (not in git)
│   ├── configs.example.yml # Example configuration file
│   ├── .env                # Environment variables (not in git)
│   └── .env.example        # Example environment file
├── docker-compose.yml  # Docker configuration
├── Dockerfile          # Container build instructions
├── crontab             # Cron job schedule
└── README.md
```
