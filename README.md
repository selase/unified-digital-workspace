## Starterkit

## Scheduled health checks on Laravel Cloud

`SCHEDULE_HEALTH_CHECKS_ENABLED` defaults to `true`. To pause `health:check`, set the variable to `false` in the Cloud environment and redeploy so Cloud captures the updated schedule. Set it back to `true` or remove the variable and redeploy to resume the checks. After either deployment, use `php artisan schedule:list` to confirm the health entries and the backup schedules.
