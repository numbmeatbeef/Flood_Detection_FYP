<?php
/**
 * Raise alerts from the latest predictions and send pending Telegram Bot alerts.
 *   php web/cli/dispatch_alerts.php
 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$alerts = AlertService::generate();
$emails = AlertService::dispatch();
printf("Alerts raised: %d (public %d, authority %d)\n", $alerts['AlertsCreated'], $alerts['PublicNotifications'], $alerts['AuthorityNotifications']);
printf("Telegram: %d sent, %d logged to outbox, %d skipped, %d failed\n", $emails['sent'], $emails['logged'], $emails['skipped'], $emails['failed']);
exit($emails['failed'] > 0 ? 1 : 0);
