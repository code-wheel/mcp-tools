# MCP Tools - Ultimate Cron

Manage Ultimate Cron jobs via MCP Tools. Provides tools to list, inspect, run, enable, disable, and view logs for Ultimate Cron jobs.

## Tools (6)

| Tool | Description | Write Operation |
|------|-------------|-----------------|
| `mcp_ultimate_cron_list_jobs` | List all Ultimate Cron jobs with their status | No |
| `mcp_ultimate_cron_get_job` | Get detailed information about a specific job | No |
| `mcp_ultimate_cron_run` | Execute a specific job immediately | Yes |
| `mcp_ultimate_cron_enable` | Enable a disabled job | Yes |
| `mcp_ultimate_cron_disable` | Disable a job to prevent it from running | Yes |
| `mcp_ultimate_cron_logs` | Get recent execution logs for a job | No |

## Requirements

- mcp_tools (base module)
- ultimate_cron (contrib module) - https://www.drupal.org/project/ultimate_cron;
  on Drupal 12, 2.0.0-rc1 or later

## Installation

```bash
composer require drupal/ultimate_cron:^2@rc
drush en ultimate_cron mcp_tools_ultimate_cron
```

## Usage Examples

### Run a Job Immediately

```
User: "Run the search_cron job now"

AI calls: mcp_ultimate_cron_run(
  id: "search_cron"
)

Response:
{
  "success": true,
  "message": "Job 'search_cron' executed successfully.",
  "data": {
    "id": "search_cron",
    "title": "Search index",
    "duration_seconds": 5.23,
    "executed_at": "2024-01-15 14:45:00"
  }
}
```

### View Job Logs

```
User: "Show me the last 10 runs of system_cron"

AI calls: mcp_ultimate_cron_logs(
  id: "system_cron",
  limit: 10
)

Response:
{
  "success": true,
  "data": {
    "job_id": "system_cron",
    "job_title": "System cron",
    "logs": [
      {
        "lid": "12345",
        "start_time": "2024-01-15 10:30:00",
        "end_time": "2024-01-15 10:30:02",
        "duration": 2.5,
        "init_message": "",
        "message": "Completed successfully",
        "severity": "info",
        "severity_code": 6
      },
      ...
    ],
    "count": 10,
    "limit": 10
  }
}
```

Use `mcp_ultimate_cron_list_jobs` to see all available jobs on your site.

## Security

- Write operations (run, enable, disable) require appropriate scope via AccessManager
- All write operations are logged via AuditLogger
- Read operations (list, get, logs) are available with standard access
- Locked jobs cannot be run until they are unlocked
