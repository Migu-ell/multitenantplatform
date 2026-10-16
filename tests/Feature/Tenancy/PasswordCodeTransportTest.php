<?php

use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

test('staff reset codes reach only the shop admin through the configured mail transport', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('otp_transport_'.$suffix, 'otp-transport-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $staff = User::create([
        'name' => 'Synthetic cashier',
        'email' => 'cashier-'.$suffix.'@example.test',
        'password' => 'staff password',
        'role' => 'cashier',
        'is_active' => true,
    ]);

    config()->set('mail.mailers.otp_primary', ['transport' => 'array']);
    config()->set('mail.mailers.otp_secondary', ['transport' => 'array']);
    Mail::setDefaultDriver('otp_primary');
    $primary = Mail::mailer('otp_primary')->getSymfonyTransport();
    $secondary = Mail::mailer('otp_secondary')->getSymfonyTransport();
    expect($primary)->toBeInstanceOf(ArrayTransport::class)
        ->and($secondary)->toBeInstanceOf(ArrayTransport::class);

    $codes = app(TenantPasswordChallenge::class);
    $codes->issue($staff, 'staff_reset', $admin);
    expect($primary->messages())->toHaveCount(1)
        ->and($secondary->messages())->toHaveCount(0);

    $first = $primary->messages()->first()->getOriginalMessage();
    expect($first)->toBeInstanceOf(Email::class)
        ->and(array_map(static fn ($address) => $address->getAddress(), $first->getTo()))->toBe([$admin->email])
        ->and(preg_match('/Your six-digit code is:\s*[0-9]{6}\b/', (string) $first->getTextBody()))->toBe(1);

    $this->travel(61)->seconds();
    Mail::setDefaultDriver('otp_secondary');
    $codes->issue($staff, 'staff_reset', $admin);
    expect($primary->messages())->toHaveCount(1)
        ->and($secondary->messages())->toHaveCount(1);

    $second = $secondary->messages()->first()->getOriginalMessage();
    expect($second)->toBeInstanceOf(Email::class)
        ->and(array_map(static fn ($address) => $address->getAddress(), $second->getTo()))->toBe([$admin->email])
        ->and(preg_match('/Your six-digit code is:\s*[0-9]{6}\b/', (string) $second->getTextBody()))->toBe(1);

    $this->travelBack();
});
