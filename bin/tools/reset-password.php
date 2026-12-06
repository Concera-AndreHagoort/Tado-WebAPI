<?php

declare(strict_types=1);

// Local administrator recovery only. Never place this file under public/.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run this tool as root from a local trusted terminal.\n");
    exit(1);
}
if ($argc === 2 && $argv[1] === '--help') {
    echo "Usage: sudo php bin/tools/reset-password.php\nInteractive recovery of an active administrator. No password arguments.\n";
    exit(0);
}
if ($argc !== 1 || !stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
    fwrite(STDERR, "An interactive terminal is required; do not pipe passwords or use arguments.\n");
    exit(1);
}

require __DIR__.'/../../src/Core.php';
require __DIR__.'/../../src/UserAccounts.php';
use Climate\Core;
use Climate\UserAccounts;

/** Read input without trimming significant password whitespace. */
function recoveryInput(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $line = fgets(STDIN);
    if ($line === false) throw new RuntimeException('Input cancelled.');
    return rtrim($line, "\r\n");
}

/** Restore the original terminal settings on cancellation or normal exit. */
$terminalMode = null;
$restore = static function () use (&$terminalMode): void {
    if ($terminalMode !== null) {
        exec('stty '.escapeshellarg($terminalMode).' < /dev/tty', $unused, $status);
        if ($status === 0) $terminalMode = null;
    }
};
register_shutdown_function($restore);
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
        pcntl_signal($signal, static function (int $signal) use ($restore): never {
            $restore();
            fwrite(STDERR, "\nCancelled.\n");
            exit(128+$signal);
        });
    }
}

$db = null;
$stage = 'database connection';
try {
    $db = Core::db();
    $stage = 'account selection';
    $admins = $db->query("SELECT u.id,u.email,u.tenant_id FROM users u LEFT JOIN user_account_state s ON s.user_id=u.id WHERE u.role='admin' AND COALESCE(s.enabled,1)=1 ORDER BY u.email")->fetchAll(PDO::FETCH_ASSOC);
    if (!$admins) throw new RuntimeException('No active administrator found.');
    echo "Active administrator accounts:\n";
    foreach ($admins as $i => $account) {
        printf("  %d. %s (tenant %s)\n", $i+1, $account['email'], $account['tenant_id']);
    }
    $choice = trim(recoveryInput('Select account number: '));
    if (!ctype_digit($choice) || (int)$choice < 1 || (int)$choice > count($admins)) {
        throw new RuntimeException('Invalid account selection.');
    }
    $selected = $admins[(int)$choice-1];
    echo "Resetting {$selected['email']} will revoke its browser sessions and passkeys. API keys are unchanged.\n";
    if (recoveryInput('Type RESET to continue: ') !== 'RESET') {
        echo "Cancelled. No changes made.\n";
        exit(0);
    }
    $stage = 'password entry';
    // Retry validation without selecting the account again.
    for (;;) {
    exec('stty -g < /dev/tty', $mode, $status);
    if ($status !== 0 || count($mode) !== 1 || trim($mode[0]) === '') throw new RuntimeException('Cannot read terminal settings.');
    $terminalMode = trim($mode[0]);
    try {
        exec('stty -echo < /dev/tty', $unused, $status);
        if ($status !== 0) throw new RuntimeException('Cannot hide password input.');
        $password = recoveryInput('New password (14-1024 bytes): ');
        echo "\n";
        $confirm = recoveryInput('Repeat new password: ');
        echo "\n";
    } finally {
        $restore();
    }
    if ($terminalMode !== null) throw new RuntimeException('Could not restore terminal settings.');
    try {
        if ($password !== $confirm) throw new InvalidArgumentException('Passwords do not match.');
        $hash = password_hash(UserAccounts::password($password, true), PASSWORD_ARGON2ID);
        unset($password, $confirm);
        break;
    } catch (InvalidArgumentException $e) {
        unset($password, $confirm);
        fwrite(STDERR, $e->getMessage()."; try again or press Ctrl+C to cancel.\n");
    }
    }
    $stage = 'transactional password reset';
    $db->beginTransaction();
    // Same lock order as UserAccounts::manage(): tenant first, user second.
    $lock = $db->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');
    $lock->execute([$selected['tenant_id']]);
    if (!$lock->fetchColumn()) throw new RuntimeException('Tenant no longer exists.');
    $id = (string)$selected['id'];
    $user = UserAccounts::byId($db, $id, true);
    if (!$user || $user['role'] !== 'admin' || !(bool)$user['enabled'] || $user['email'] !== $selected['email'] || (string)$user['tenant_id'] !== (string)$selected['tenant_id']) {
        throw new RuntimeException('Account changed; run the tool again.');
    }
    $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$hash, $id]);
    UserAccounts::revokeUserSessions($db, $id);
    $db->prepare('DELETE FROM user_passkeys WHERE user_id=?')->execute([$id]);
    $db->prepare('DELETE FROM passkey_challenges WHERE user_id=?')->execute([$id]);
    $db->commit();
    echo "Password successfully reset for {$selected['email']}.\n";
    echo "Sign in again with email and password. Register new passkeys if required.\n";
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    // Do not leak configuration, credentials or database exception details.
    $message = $e instanceof PDOException ? 'Database operation failed; check the configuration and schema.' : ($e instanceof InvalidArgumentException || get_class($e) === RuntimeException ? $e->getMessage() : 'Unexpected error.');
    fwrite(STDERR, "Recovery failed ($stage): $message\n");
    exit(1);
}
