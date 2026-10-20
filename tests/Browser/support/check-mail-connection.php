<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$sender = $argv[1] ?? '';
if (! filter_var($sender, FILTER_VALIDATE_EMAIL)
    || config('mail.default') !== 'smtp'
    || config('mail.mailers.smtp.host') !== 'smtp.gmail.com'
    || (int) config('mail.mailers.smtp.port') !== 587
    || config('mail.mailers.smtp.username') !== $sender
    || config('mail.from.address') !== $sender
) {
    throw new LogicException('The local Gmail sender configuration does not match the requested sender.');
}
$transport = Mail::mailer('smtp')->getSymfonyTransport();
if (! $transport instanceof EsmtpTransport) {
    throw new LogicException('The local mailer must use the SMTP transport.');
}
try {
    $transport->start();
    $transport->stop();
    echo json_encode(['smtp_authentication' => 'passed', 'message_sent' => false, 'local_only' => true], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    $category = preg_match('/\b(530|534|535)\b/', $error->getMessage()) ? 'authentication_rejected' : 'connection_failed';
    echo json_encode(['smtp_authentication' => 'failed', 'reason' => $category, 'message_sent' => false], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(1);
}
