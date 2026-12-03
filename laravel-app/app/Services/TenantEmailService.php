<?php

namespace App\Services;

use App\Mail\TenantProUpdateMail;
use App\Models\Invitation;
use App\Models\Invoice;
use App\Models\MaintenanceRequest;
use App\Models\Payment;
use App\Models\SupportMessage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class TenantEmailService
{
    /** @var array<int, array<int, Invoice>> Stack of invoice buffers for batched billing emails. */
    private array $invoiceFrames = [];

    public function sendSubscriptionLocked(User $landlord, ?Carbon $dueDate): bool
    {
        return $this->send($landlord, [
            'subjectLine' => 'Starmax Tenant Services tenant operations are locked',
            'preheader' => 'Your subscription has expired and tenant operations are temporarily locked.',
            'title' => 'Subscription expired',
            'introLines' => [
                'Hi '.$this->firstName($landlord).',',
                'Your Starmax Tenant Services subscription has expired. Tenant billing, payments, maintenance, invitations and support operations are now locked.',
                'Your account remains available so you can review the subscription status. Operations unlock immediately after an administrator records your renewal.',
            ],
            'details' => [
                'Expired on' => $dueDate?->format('d M Y, H:i') ?? 'Renewal date reached',
                'Monthly service fee' => 'KES '.number_format((float) ($landlord->monthly_service_fee ?? 0), 2),
                'Current status' => 'Past due — operations locked',
            ],
            'actionLabel' => 'View subscription status',
            'actionUrl' => rtrim(config('app.url'), '/').'/admin/dashboard',
            'footerText' => 'If you have already paid, contact the Starmax Tenant Services administrator with your payment reference.',
            'eyebrow' => 'Subscription notice',
            'highlightLabel' => 'Access status',
            'highlightValue' => 'Tenant operations locked',
        ]);
    }

    public function sendSubscriptionRenewed(User $landlord): bool
    {
        return $this->send($landlord, [
            'subjectLine' => 'Starmax Tenant Services subscription renewed',
            'preheader' => 'Your subscription is active and tenant operations are available again.',
            'title' => 'Subscription active',
            'introLines' => [
                'Hi '.$this->firstName($landlord).',',
                'Your Starmax Tenant Services subscription renewal has been recorded successfully.',
                'Tenant billing, payments, maintenance, invitations and support operations are available immediately.',
            ],
            'details' => [
                'Paid until' => $landlord->service_paid_until
                    ?->timezone(config('deployment.subscription_timezone', 'Africa/Nairobi'))
                    ->format('d M Y, H:i') ?? 'Not specified',
                'Subscription status' => 'Active',
                'Monthly service fee' => 'KES '.number_format((float) ($landlord->monthly_service_fee ?? 0), 2),
            ],
            'actionLabel' => 'Open Starmax Tenant Services portal',
            'actionUrl' => rtrim(config('app.url'), '/').'/admin/dashboard',
            'footerText' => 'Thank you for keeping your Starmax Tenant Services subscription active.',
            'eyebrow' => 'Payment confirmation',
            'highlightLabel' => 'Access status',
            'highlightValue' => 'All operations unlocked',
        ]);
    }

    public function sendSubscriptionDueReminder(User $landlord, Carbon $dueDate, int $daysUntilDue): bool
    {
        $dueText = $dueDate->format('d M Y');

        return $this->send($landlord, [
            'subjectLine' => $daysUntilDue === 0
                ? 'Starmax Tenant Services subscription due today'
                : 'Starmax Tenant Services subscription renewal reminder',
            'preheader' => $daysUntilDue === 0
                ? 'Your Starmax Tenant Services subscription is due today.'
                : 'Your Starmax Tenant Services subscription renewal date is approaching.',
            'title' => $daysUntilDue === 0 ? 'Subscription due today' : 'Subscription renewal reminder',
            'introLines' => [
                'Hi '.$this->firstName($landlord).',',
                $daysUntilDue === 0
                    ? 'Your Starmax Tenant Services subscription is due today. Please renew to avoid an interruption to tenant operations.'
                    : 'Your Starmax Tenant Services subscription is due in '.$daysUntilDue.' day'.($daysUntilDue === 1 ? '' : 's').'.',
            ],
            'details' => [
                'Renewal date' => $dueText,
                'Monthly service fee' => 'KES '.number_format((float) ($landlord->monthly_service_fee ?? 0), 2),
                'Subscription status' => ucfirst(str_replace('_', ' ', (string) $landlord->billing_status)),
            ],
            'actionLabel' => 'Open Starmax Tenant Services portal',
            'actionUrl' => rtrim(config('app.url'), '/').'/admin/dashboard',
            'footerText' => 'You will receive one reminder for each scheduled interval before your renewal date.',
        ]);
    }

    /**
     * One reminder per tenant covering every outstanding bill, instead of one
     * email per rent/water/garbage invoice.
     *
     * @param  array<int, array{invoice: Invoice, daysUntilDue: int}>  $triggered
     * @param  iterable<Invoice>  $openInvoices
     */
    public function sendBillingReminder(User $tenant, array $triggered, iterable $openInvoices): bool
    {
        if ($triggered === []) {
            return false;
        }

        $today = now()->startOfDay();
        $invoices = collect($openInvoices)
            ->merge(array_column($triggered, 'invoice'))
            ->filter(fn ($invoice) => $invoice instanceof Invoice && $invoice->balance_amount > 0)
            ->unique('id')
            ->sortBy(fn (Invoice $invoice) => $invoice->due_date?->timestamp ?? PHP_INT_MAX)
            ->values();
        $invoices->each(fn (Invoice $invoice) => $invoice->loadMissing(['tenant', 'unit.property']));

        $days = array_column($triggered, 'daysUntilDue');
        $maxOverdue = max(0, -min($days));
        $nearestDue = collect($days)->filter(fn (int $value) => $value >= 0)->min();
        $total = $this->formatKes($invoices->sum(fn (Invoice $invoice) => $invoice->balance_amount));
        $billCount = $invoices->count().' bill'.($invoices->count() === 1 ? '' : 's');

        if ($maxOverdue > 0) {
            $title = 'Payment overdue';
            $message = 'Some of your bills are overdue by up to '.$maxOverdue.' day'.($maxOverdue === 1 ? '' : 's').'. Please clear the balance to keep your account in good standing.';
            $eyebrow = 'Overdue reminder';
        } elseif ($nearestDue === 0) {
            $title = 'Bills due today';
            $message = 'Your bills are due today. Everything outstanding is listed below so you can pay it in one go.';
            $eyebrow = 'Payment reminder';
        } else {
            $title = 'Bills due in '.$nearestDue.' day'.($nearestDue === 1 ? '' : 's');
            $message = 'This is a friendly reminder that your next bills are due in '.$nearestDue.' day'.($nearestDue === 1 ? '' : 's').'. Everything outstanding is listed below.';
            $eyebrow = 'Payment reminder';
        }

        $document = $this->statementDocument($tenant, $invoices, 'balance', function (Invoice $invoice) use ($today) {
            if (! $invoice->due_date) {
                return null;
            }
            $daysUntilDue = (int) $today->diffInDays($invoice->due_date->copy()->startOfDay(), false);

            return match (true) {
                $daysUntilDue < 0 => 'overdue '.abs($daysUntilDue).' day'.(abs($daysUntilDue) === 1 ? '' : 's'),
                $daysUntilDue === 0 => 'due today',
                default => 'due '.$invoice->due_date->format('d M'),
            };
        });

        return $this->sendBillingThread($tenant, [
            'preheader' => $title.' · '.$billCount.' · '.$total.' outstanding.',
            'title' => $title,
            'introLines' => [
                'Hi '.$this->firstName($tenant).',',
                $message,
            ],
            'actionLabel' => 'Pay in the Starmax app',
            'actionUrl' => $this->tenantAppUrl(),
            'footerText' => 'Reminders, new bills and receipts for this month are kept in this one email thread. Already paid? You can ignore this reminder.',
            'eyebrow' => $eyebrow,
            'document' => $document,
        ]);
    }
    /**
     * @param  iterable<Invoice>  $moveInInvoices  Bills to include as a single statement in this email.
     */
    public function tenantAccountCreated(Tenant $tenant, iterable $moveInInvoices = []): bool
    {
        $tenant->loadMissing(['user', 'unit.property']);

        return $this->send($tenant->user, $this->withMoveInStatement($tenant, $moveInInvoices, [
            'subjectLine' => 'Your Starmax Tenant Services account is ready',
            'preheader' => 'Your Starmax Tenant Services account and apartment assignment are ready.',
            'title' => 'Welcome to Starmax Tenant Services',
            'introLines' => [
                'Hi '.$this->firstName($tenant->user).',',
                'Your Starmax Tenant Services account has been created and linked to your apartment. You can now sign in to view invoices, payments, maintenance, and property updates.',
                'For security, your M-Pesa payment details are managed only by you from the Starmax Tenant Services Android app. Your landlord cannot edit them from the admin portal.',
            ],
            'details' => [
                'Login email' => $tenant->user?->email ?? 'Not specified',
                'Property' => $tenant->unit?->property?->name ?? 'Not specified',
                'Unit' => $tenant->unit?->unit_number ?? 'Not specified',
                'Monthly rent' => $tenant->unit?->rent_amount_formatted ?? 'Not specified',
                'Move-in date' => $tenant->move_in_date
                    ? date('d M Y', strtotime((string) $tenant->move_in_date))
                    : 'Not specified',
            ],
            'actionLabel' => 'Open Starmax Tenant Services',
            'actionUrl' => $this->tenantAppUrl(),
            'footerText' => 'If you do not know your password, use Reset Password on the login screen to create a new one.',
        ]));
    }

    public function landlordInvitation(Invitation $invitation): bool
    {
        $inviteUrl = $this->inviteUrl($invitation);

        return $this->sendToAddress($invitation->email, $invitation->invitee_name, [
            'subjectLine' => 'You have been invited to Starmax Tenant Services',
            'preheader' => 'Accept your Starmax Tenant Services landlord invitation.',
            'title' => 'Welcome to Starmax Tenant Services',
            'introLines' => [
                'Hello '.$this->displayName($invitation->invitee_name).',',
                'You have been invited to join Starmax Tenant Services as a landlord. Accept the invitation to set up your access and start managing properties, units, rent, and maintenance.',
                $invitation->message ?: 'Starmax Tenant Services helps you manage property operations from one clean dashboard.',
            ],
            'details' => array_filter([
                'Business name' => $invitation->business_name,
                'Invitation code' => $invitation->code,
                'Expires on' => $invitation->expires_at?->format('d M Y'),
            ]),
            'actionLabel' => 'Accept invitation',
            'actionUrl' => $inviteUrl,
            'footerText' => 'If you were not expecting this invitation, you can ignore this email.',
        ]);
    }

    public function tenantInvitation(Invitation $invitation, array $options = []): bool
    {
        $invitation->loadMissing(['property', 'unit']);

        $loginEmail = strtolower(trim((string) ($options['loginEmail'] ?? $invitation->email ?? '')));
        $temporaryPassword = (string) ($options['temporaryPassword'] ?? '');
        $firstTimeSetup = (bool) ($options['firstTimeSetup'] ?? false);
        $downloadUrl = $this->tenantAppDownloadUrl();

        $details = array_filter([
            'Property' => $invitation->property?->name,
            'Unit' => $invitation->unit?->unit_number,
            'Invitation code' => $invitation->code,
            'Login email' => $loginEmail ?: null,
            'Temporary password' => $temporaryPassword !== '' ? $temporaryPassword : null,
            'Move-in date' => data_get($invitation->metadata, 'move_in_date'),
            'Monthly rent' => data_get($invitation->metadata, 'rent_amount')
                ? 'KSh '.number_format((float) data_get($invitation->metadata, 'rent_amount'), 2)
                : null,
            'Deposit' => data_get($invitation->metadata, 'deposit_amount')
                ? 'KSh '.number_format((float) data_get($invitation->metadata, 'deposit_amount'), 2)
                : null,
            'Expires on' => $invitation->expires_at?->format('d M Y'),
            'Android app download' => $downloadUrl,
        ]);

        $introLines = [
            'Hello '.$this->displayName($invitation->invitee_name).',',
            'You have been invited to join Starmax Tenant Services for '.$invitation->property?->name.', Unit '.$invitation->unit?->unit_number.'.',
            $firstTimeSetup
                ? 'Your tenant login has been prepared. Use the login email and temporary password below, then change your password after your first successful sign-in.'
                : 'Use your existing Starmax Tenant Services account. If you do not remember your password, use Reset Password on the app login screen.',
            'Open the invitation instructions link, install the Android app if needed, then sign in and accept your invitation code from Account -> Accept Invitation.',
        ];

        $footerText = $firstTimeSetup
            ? 'For security, change your temporary password after first login. Your landlord cannot edit your M-Pesa details.'
            : 'If you cannot sign in, use Reset Password in the app. Your landlord cannot edit your M-Pesa details.';

        $payload = [
            'subjectLine' => 'You have been invited to join Starmax Tenant Services',
            'preheader' => 'Open app onboarding instructions and accept your Starmax Tenant Services invitation.',
            'title' => 'You have a tenant invitation',
            'introLines' => $introLines,
            'details' => $details,
            'actionLabel' => 'Open invitation instructions',
            'actionUrl' => $this->tenantInviteUrl($invitation),
            'footerText' => $footerText,
        ];

        $moveInTenant = $options['moveInTenant'] ?? null;
        $moveInInvoices = array_values($options['moveInInvoices'] ?? []);
        if ($moveInTenant instanceof Tenant && $moveInInvoices !== []) {
            $moveInTenant->loadMissing('user');
            if (strcasecmp((string) $moveInTenant->user?->email, (string) $invitation->email) === 0) {
                $payload = $this->withMoveInStatement($moveInTenant, $moveInInvoices, $payload);
            } else {
                $this->sendInvoiceStatements($moveInInvoices);
            }
        }

        return $this->sendToAddress($invitation->email, $invitation->invitee_name, $payload);
    }

    /**
     * @param  iterable<Invoice>  $moveInInvoices  Bills to include as a single statement in this email.
     */
    public function tenantAssigned(Tenant $tenant, iterable $moveInInvoices = []): bool
    {
        $tenant->loadMissing(['user', 'unit.property']);

        return $this->send($tenant->user, $this->withMoveInStatement($tenant, $moveInInvoices, [
            'subjectLine' => 'Your apartment has been assigned',
            'preheader' => 'Your Starmax Tenant Services unit assignment is now active.',
            'title' => 'Your apartment is ready in Starmax Tenant Services',
            'introLines' => [
                'Hi '.$this->firstName($tenant->user).',',
                'Your landlord has assigned you to a unit. You can now view rent bills, payments, maintenance, and property updates from your Starmax Tenant Services app.',
            ],
            'details' => [
                'Property' => $tenant->unit?->property?->name ?? 'Not specified',
                'Unit' => $tenant->unit?->unit_number ?? 'Not specified',
                'Floor' => $tenant->unit?->floor === null ? 'Not specified' : 'Floor '.$tenant->unit->floor,
                'Monthly rent' => $tenant->unit?->rent_amount_formatted ?? 'Not specified',
                'Move-in date' => $tenant->move_in_date
                    ? date('d M Y', strtotime((string) $tenant->move_in_date))
                    : 'Not specified',
            ],
            'actionLabel' => 'Open Starmax Tenant Services',
            'actionUrl' => $this->tenantAppUrl(),
            'footerText' => 'If anything looks wrong, please contact your landlord or property manager.',
        ]));
    }

    public function tenancyClosed(Tenant $tenant): bool
    {
        $tenant->loadMissing(['user', 'unit.property']);

        return $this->send($tenant->user, [
            'subjectLine' => 'Your tenancy has been closed',
            'preheader' => 'Your unit has been marked vacant in Starmax Tenant Services.',
            'title' => 'Tenancy closed',
            'introLines' => [
                'Hi '.$this->firstName($tenant->user).',',
                'Your tenancy record has been closed and the unit is now marked as vacant.',
            ],
            'details' => [
                'Property' => $tenant->unit?->property?->name ?? 'Not specified',
                'Unit' => $tenant->unit?->unit_number ?? 'Not specified',
                'Closing date' => $tenant->move_out_date
                    ? date('d M Y', strtotime((string) $tenant->move_out_date))
                    : now()->format('d M Y'),
            ],
            'footerText' => 'Thank you for using Starmax Tenant Services.',
        ]);
    }

    /**
     * Inside batchInvoiceEmails()/captureInvoiceEmails() the invoice is buffered
     * so rent, water, garbage and deposit bills reach the tenant as one statement.
     */
    public function invoiceCreated(Invoice $invoice): bool
    {
        if ($this->invoiceFrames !== []) {
            $this->invoiceFrames[array_key_last($this->invoiceFrames)][] = $invoice;

            return true;
        }

        $invoice->loadMissing(['tenant', 'unit.property']);

        return $this->sendBillStatement($invoice->tenant, collect([$invoice]));
    }

    /**
     * Runs the callback and emails every invoice created inside it as one
     * combined statement per tenant. Nested batches merge into the outer one.
     */
    public function batchInvoiceEmails(callable $callback): mixed
    {
        $result = $this->collectInvoices($callback, $invoices);

        if ($this->invoiceFrames !== []) {
            $key = array_key_last($this->invoiceFrames);
            $this->invoiceFrames[$key] = array_merge($this->invoiceFrames[$key], $invoices);
        } else {
            $this->sendInvoiceStatements($invoices);
        }

        return $result;
    }

    /**
     * Runs the callback and returns the invoices it created without emailing
     * them, so the caller can include them in another email (e.g. onboarding).
     *
     * @param  array<int, Invoice>|null  $invoices
     */
    public function captureInvoiceEmails(callable $callback, ?array &$invoices = null): mixed
    {
        return $this->collectInvoices($callback, $invoices);
    }

    public function paymentReceived(Payment $payment): bool
    {
        $payment->loadMissing(['invoice.tenant', 'invoice.unit.property.landlord']);
        $invoice = $payment->invoice;

        $details = [
            'Property' => $invoice?->unit?->property?->name ?? 'Not specified',
            'Unit' => $invoice?->unit?->unit_number ?? 'Not specified',
            'Amount paid' => 'KSh '.number_format((float) $payment->amount, 2),
            'Payment method' => $payment->method ?: 'Not specified',
            'Payment phone' => $payment->payment_phone ?: 'Not captured',
            'M-Pesa receipt' => $payment->mpesa_receipt ?: 'Not captured',
            'Reference' => $payment->reference ?: 'Not specified',
            'Invoice balance' => $invoice?->balance_amount_formatted ?? 'Not specified',
            'Paid at' => $payment->paid_at?->format('d M Y H:i') ?? now()->format('d M Y H:i'),
        ];

        $tenantSent = $invoice?->tenant
            ? $this->sendBillingThread($invoice->tenant, [
                'preheader' => 'We have received your payment of '.$this->formatKes($payment->amount).'.',
                'title' => 'Payment received',
                'introLines' => [
                    'Hi '.$this->firstName($invoice->tenant).',',
                    'Thank you. We have recorded your payment of '.$this->formatKes($payment->amount).'. The bills it covered and your remaining balance are below.',
                ],
                'details' => [
                    'Payment method' => $payment->method ?: 'Not specified',
                    'M-Pesa receipt' => $payment->mpesa_receipt ?: 'Not captured',
                    'Reference' => $payment->reference ?: 'Not specified',
                    'Paid at' => $payment->paid_at?->format('d M Y H:i') ?? now()->format('d M Y H:i'),
                ],
                'actionLabel' => 'View payment',
                'actionUrl' => $this->tenantAppUrl(),
                'footerText' => 'Keep this email as your payment confirmation.',
                'eyebrow' => 'Payment receipt',
                'document' => $this->receiptDocument($payment, $invoice->tenant),
            ])
            : false;
        $stakeholders = collect([$invoice?->unit?->property?->landlord])
            ->merge(User::query()
                ->where('is_active', true)
                ->whereHas('role', fn ($query) => $query->whereIn('name', ['ADMIN', 'SUPER_ADMIN']))
                ->get())
            ->filter(fn ($user) => $user?->email)
            ->reject(fn ($user) => $user->id === $invoice?->tenant?->id)
            ->unique('email');

        foreach ($stakeholders as $recipient) {
            $this->send($recipient, [
                'subjectLine' => 'Tenant payment confirmed',
                'preheader' => 'A tenant payment has been completed and recorded.',
                'title' => 'Payment confirmation',
                'introLines' => [
                    'Hi '.$this->firstName($recipient).',',
                    ($invoice?->tenant?->name ?? 'A tenant').' has completed a payment. The invoice and receipt details are below.',
                ],
                'details' => ['Tenant' => $invoice?->tenant?->name ?? 'Not specified'] + $details,
                'actionLabel' => 'View invoices',
                'actionUrl' => rtrim(config('app.url'), '/').'/admin/invoices',
                'footerText' => 'This confirmation was generated automatically by Starmax Tenant Services.',
            ]);
        }

        return $tenantSent;
    }

    public function maintenanceUpdated(MaintenanceRequest $maintenanceRequest, ?string $previousStatus = null): bool
    {
        $maintenanceRequest->loadMissing(['tenant', 'unit.property', 'assignedTo']);

        return $this->send($maintenanceRequest->tenant, [
            'subjectLine' => 'Maintenance request updated',
            'preheader' => 'There is an update on your maintenance request.',
            'title' => 'Maintenance update',
            'introLines' => [
                'Hi '.$this->firstName($maintenanceRequest->tenant).',',
                'Your maintenance request has been updated.',
            ],
            'details' => array_filter([
                'Request' => $maintenanceRequest->title,
                'Property' => $maintenanceRequest->unit?->property?->name ?? 'Not specified',
                'Unit' => $maintenanceRequest->unit?->unit_number ?? 'Not specified',
                'Previous status' => $previousStatus,
                'Current status' => $maintenanceRequest->status,
                'Assigned to' => $maintenanceRequest->assignedTo?->name,
                'Resolved on' => $maintenanceRequest->resolved_at?->format('d M Y H:i'),
            ], fn ($value) => $value !== null && $value !== ''),
            'actionLabel' => 'Open request',
            'actionUrl' => $this->tenantAppUrl(),
            'footerText' => 'We will keep you updated as the request progresses.',
        ]);
    }

    public function supportMessageReceived(SupportMessage $message): int
    {
        $message->loadMissing([
            'conversation.tenant.tenant.unit.property.landlord',
            'sender',
        ]);

        $tenant = $message->conversation?->tenant;
        $tenancy = $tenant?->tenant;
        $unit = $tenancy?->unit;
        $property = $unit?->property;

        $recipients = collect();

        if ($property?->landlord?->email) {
            $recipients->push($property->landlord);
        }

        User::whereHas('role', fn ($role) => $role->whereIn('name', ['SUPER_ADMIN', 'ADMIN']))
            ->whereNotNull('email')
            ->get()
            ->each(fn (User $user) => $recipients->push($user));

        $sent = 0;
        foreach ($recipients->unique('email') as $recipient) {
            $emailSent = $this->send($recipient, [
                'subjectLine' => 'New tenant chat message',
                'preheader' => 'A tenant has sent a new message from the Starmax Tenant Services app.',
                'title' => 'New tenant message',
                'introLines' => [
                    'Hello '.$this->firstName($recipient).',',
                    'A tenant has sent a new chat message from the Starmax Tenant Services Android app. The full tenant and apartment details are below.',
                ],
                'details' => [
                    'Tenant name' => $tenant?->name ?? 'Unknown tenant',
                    'Tenant email' => $tenant?->email ?? 'No email',
                    'Tenant phone' => $tenant?->phone_number ?? 'No phone',
                    'Apartment / Property' => $property?->name ?? 'Not linked',
                    'Room / Unit' => $unit?->unit_number ? 'Unit '.$unit->unit_number : 'Not linked',
                    'Floor' => $unit?->floor === null ? 'Not specified' : 'Floor '.$unit->floor,
                    'Topic' => $message->topic,
                    'Message' => $message->body,
                    'Sent at' => $message->created_at?->format('d M Y H:i') ?? now()->format('d M Y H:i'),
                ],
                'actionLabel' => 'Open admin chat',
                'actionUrl' => rtrim(config('app.url'), '/').'/admin/chats?conversation_id='.$message->conversation_id,
                'footerText' => 'Reply from the Starmax Tenant Services admin portal so the tenant can see your response in the app.',
            ]);

            if ($emailSent) {
                $sent++;
            }
        }

        return $sent;
    }

    private function send(?User $user, array $payload): bool
    {
        if (! $user?->email) {
            return false;
        }

        return $this->sendToAddress($user->email, $user->name, $payload, $user->id);
    }

    private function sendToAddress(?string $email, ?string $name, array $payload, ?string $userId = null): bool
    {
        if (! $email) {
            return false;
        }

        try {
            Mail::to($email, $name)->send(new TenantProUpdateMail(...$payload));
            Log::info('Starmax Tenant Services email update sent', [
                'user_id' => $userId,
                'email' => $email,
                'subject' => $payload['subjectLine'] ?? null,
            ]);

            return true;
        } catch (Throwable $exception) {
            Log::error('Starmax Tenant Services email update failed', [
                'user_id' => $userId,
                'email' => $email,
                'subject' => $payload['subjectLine'] ?? null,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function firstName(?User $user): string
    {
        return $user?->first_name ?: strtok((string) $user?->name, ' ') ?: 'there';
    }

    private function displayName(?string $name): string
    {
        return trim((string) $name) !== '' ? trim((string) $name) : 'there';
    }

    private function inviteUrl(Invitation $invitation): string
    {
        return rtrim(config('app.url'), '/').'/invite/'.$invitation->code;
    }

    private function tenantInviteUrl(Invitation $invitation): string
    {
        $template = env(
            'TENANT_APP_INVITE_URL',
            rtrim(config('app.url'), '/').'/invite?code={code}'
        );

        return str_replace('{code}', urlencode($invitation->code), $template);
    }

    private function tenantAppUrl(): string
    {
        return env('TENANT_APP_URL', 'tenantpro://open');
    }

    private function tenantAppDownloadUrl(): string
    {
        return env('TENANT_APP_DOWNLOAD_URL', rtrim(config('app.url'), '/').'/download/apk');
    }

    /**
     * @param  array<int, Invoice>|null  $captured
     */
    private function collectInvoices(callable $callback, ?array &$captured): mixed
    {
        $this->invoiceFrames[] = [];

        try {
            return $callback();
        } finally {
            $captured = array_pop($this->invoiceFrames) ?? [];
        }
    }

    /**
     * @param  array<int, Invoice>  $invoices
     */
    private function sendInvoiceStatements(array $invoices): void
    {
        collect($invoices)
            ->unique('id')
            ->each(fn (Invoice $invoice) => $invoice->loadMissing(['tenant', 'unit.property']))
            ->groupBy('tenant_id')
            ->each(fn (Collection $group) => $this->sendBillStatement($group->first()->tenant, $group->values()));
    }

    private function sendBillStatement(?User $tenant, Collection $invoices): bool
    {
        if (! $tenant || $invoices->isEmpty()) {
            return false;
        }

        $invoices = $invoices->sortBy(fn (Invoice $invoice) => $this->billingSortOrder($invoice))->values();
        $previousBalance = (float) Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['PENDING', 'PARTIAL', 'OVERDUE'])
            ->whereNotIn('id', $invoices->pluck('id'))
            ->get(['total_amount', 'paid_amount'])
            ->sum(fn (Invoice $invoice) => $invoice->balance_amount);
        $document = $this->statementDocument($tenant, $invoices, 'total', null, $previousBalance);
        $names = $this->joinNames($invoices->map(fn (Invoice $invoice) => strtolower($this->billingLabel($invoice)))->unique()->values()->all());
        $single = $invoices->count() === 1;

        return $this->sendBillingThread($tenant, [
            'preheader' => ($single ? 'New '.$names.' bill' : 'New bills: '.$names).' · '.$document['balance'].' due.',
            'title' => $single ? 'New '.$names.' bill' : 'Your new bills',
            'introLines' => [
                'Hi '.$this->firstName($tenant).',',
                $single
                    ? 'A new '.$names.' bill has been issued for your unit.'
                    : 'We have issued your '.$names.' bills. They are combined below so you can review and pay everything at once.',
            ],
            'actionLabel' => 'Pay in the Starmax app',
            'actionUrl' => $this->tenantAppUrl(),
            'footerText' => 'Please pay before the due date to keep your account in good standing. Reminders and receipts for this month will follow in this same email thread.',
            'eyebrow' => $single ? 'Bill issued' : 'Monthly statement',
            'document' => $document,
        ]);
    }

    private function withMoveInStatement(Tenant $tenant, iterable $moveInInvoices, array $payload): array
    {
        $invoices = collect($moveInInvoices)
            ->filter(fn ($invoice) => $invoice instanceof Invoice)
            ->unique('id')
            ->each(fn (Invoice $invoice) => $invoice->loadMissing(['tenant', 'unit.property']))
            ->sortBy(fn (Invoice $invoice) => $this->billingSortOrder($invoice))
            ->values();

        if ($invoices->isEmpty() || ! $tenant->user) {
            return $payload;
        }

        $document = $this->statementDocument($tenant->user, $invoices, 'total');
        $document['label'] = 'Move-in statement';
        $document['showDetails'] = true;
        $payload['introLines'][] = 'Your move-in bills ('.$this->joinNames($invoices->map(fn (Invoice $invoice) => strtolower($this->billingLabel($invoice)))->unique()->values()->all()).') are combined in the statement below, so this is the only email you need.';
        $payload['document'] = $document;

        return $payload;
    }

    /**
     * Billing emails for a tenant share a subject and thread id per month so
     * mail clients group new bills, reminders and receipts into one thread.
     */
    private function sendBillingThread(User $tenant, array $payload): bool
    {
        $month = now()->format('F Y');

        return $this->send($tenant, $payload + [
            'subjectLine' => 'Rent & bills · '.$month,
            'threadId' => sprintf(
                'billing.%s.%s@%s',
                $tenant->id,
                now()->format('Ym'),
                parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'starmax.local'
            ),
        ]);
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @param  'total'|'balance'  $amountField
     */
    private function statementDocument(User $tenant, Collection $invoices, string $amountField, ?callable $periodNote = null, float $previousBalance = 0.0): array
    {
        $multiUnit = $invoices->pluck('unit_id')->unique()->count() > 1;
        $first = $invoices->first();

        $lineItems = $invoices->map(function (Invoice $invoice) use ($multiUnit, $amountField, $periodNote) {
            $description = $this->billingLabel($invoice);
            if ($multiUnit && $invoice->unit?->unit_number) {
                $description .= ' · Unit '.$invoice->unit->unit_number;
            }
            if ((float) $invoice->penalty_amount > 0) {
                $description .= ' (incl. penalty)';
            }
            $note = $periodNote
                ? $periodNote($invoice)
                : ($invoice->due_date ? 'due '.$invoice->due_date->format('d M') : null);

            return [
                'description' => $description,
                'period' => $this->invoicePeriod($invoice).($note ? ' · '.$note : ''),
                'amount' => $amountField === 'balance' ? $invoice->balance_amount_formatted : $invoice->total_amount_formatted,
            ];
        })->values()->all();

        $paid = (float) $invoices->sum(fn (Invoice $invoice) => (float) $invoice->paid_amount);
        $balance = (float) $invoices->sum(fn (Invoice $invoice) => $invoice->balance_amount) + $previousBalance;
        $totals = $amountField === 'balance'
            ? ['Outstanding bills' => (string) $invoices->count()]
            : array_filter([
                'New charges' => $this->formatKes($invoices->sum(fn (Invoice $invoice) => (float) $invoice->total_amount)),
                'Already paid' => $paid > 0 ? $this->formatKes($paid) : null,
                'Previous unpaid balance' => $previousBalance > 0 ? $this->formatKes($previousBalance) : null,
            ]);
        $hasOverdue = $invoices->contains(fn (Invoice $invoice) => $invoice->balance_amount > 0
            && $invoice->due_date
            && $invoice->due_date->copy()->startOfDay()->lt(now()->startOfDay()));
        $earliestDue = $invoices
            ->filter(fn (Invoice $invoice) => $invoice->due_date && $invoice->balance_amount > 0)
            ->min(fn (Invoice $invoice) => $invoice->due_date->timestamp);

        return [
            'label' => 'Statement',
            'number' => '#ST-'.now()->format('Ym').'-'.strtoupper(substr(str_replace('-', '', (string) $tenant->id), -6)),
            'status' => $hasOverdue ? 'Overdue' : ($balance > 0 ? 'Due' : 'Paid'),
            'billTo' => $tenant->name ?: 'Tenant',
            'property' => $invoices->map(fn (Invoice $invoice) => $invoice->unit?->property?->name)->filter()->unique()->implode(', ') ?: 'Property not specified',
            'unit' => ! $multiUnit && $first?->unit?->unit_number ? 'Unit '.$first->unit->unit_number : null,
            'issueDate' => now()->format('d M Y'),
            'dueDate' => $earliestDue ? Carbon::createFromTimestamp($earliestDue)->format('d M Y') : 'Not specified',
            'lineItems' => $lineItems,
            'totals' => $totals,
            'balance' => $this->formatKes($balance),
            'balanceLabel' => 'Total due',
        ];
    }

    private function receiptDocument(Payment $payment, User $tenant): array
    {
        $allocations = collect($payment->metadata['invoice_allocations'] ?? [
            ['invoice_id' => $payment->invoice_id, 'amount' => (float) $payment->amount],
        ])->filter(fn ($allocation) => ! empty($allocation['invoice_id']));
        $invoices = Invoice::with('unit.property')
            ->whereIn('id', $allocations->pluck('invoice_id'))
            ->get()
            ->keyBy('id');
        $multiUnit = $invoices->pluck('unit_id')->unique()->count() > 1;

        $lineItems = $allocations->map(function (array $allocation) use ($invoices, $multiUnit) {
            $invoice = $invoices->get($allocation['invoice_id']);

            return [
                'description' => $invoice
                    ? $this->billingLabel($invoice).($multiUnit && $invoice->unit?->unit_number ? ' · Unit '.$invoice->unit->unit_number : '')
                    : 'Bill payment',
                'period' => $invoice ? $this->invoicePeriod($invoice).' · '.($invoice->balance_amount > 0 ? 'balance '.$invoice->balance_amount_formatted : 'paid in full') : '—',
                'amount' => $this->formatKes($allocation['amount'] ?? 0),
            ];
        })->values()->all();

        $outstanding = (float) Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['PENDING', 'PARTIAL', 'OVERDUE'])
            ->get(['total_amount', 'paid_amount'])
            ->sum(fn (Invoice $invoice) => $invoice->balance_amount);
        $first = $invoices->first();

        return [
            'label' => 'Receipt',
            'number' => $payment->mpesa_receipt ?: ($payment->reference ?: '#'.strtoupper(substr(str_replace('-', '', (string) $payment->id), -10))),
            'status' => 'Paid',
            'billTo' => $tenant->name ?: 'Tenant',
            'property' => $invoices->map(fn (Invoice $invoice) => $invoice->unit?->property?->name)->filter()->unique()->implode(', ') ?: 'Property not specified',
            'unit' => ! $multiUnit && $first?->unit?->unit_number ? 'Unit '.$first->unit->unit_number : null,
            'issueLabel' => 'Paid',
            'issueDate' => $payment->paid_at?->format('d M Y') ?? now()->format('d M Y'),
            'dueDate' => false,
            'lineItems' => $lineItems,
            'totals' => ['Amount paid' => $this->formatKes($payment->amount)],
            'balance' => $this->formatKes($outstanding),
            'balanceLabel' => 'Remaining balance',
            'showDetails' => true,
        ];
    }

    private function billingLabel(Invoice $invoice): string
    {
        return match (strtoupper((string) $invoice->billing_type)) {
            'RENT' => 'Rent',
            'WATER' => 'Water',
            'GARBAGE' => 'Garbage',
            'DEPOSIT' => 'Security deposit',
            'ELECTRICITY' => 'Electricity',
            default => ucfirst(strtolower(str_replace('_', ' ', (string) $invoice->billing_type))) ?: 'Bill',
        };
    }

    private function billingSortOrder(Invoice $invoice): string
    {
        $rank = ['RENT' => 0, 'DEPOSIT' => 1, 'WATER' => 2, 'ELECTRICITY' => 3, 'GARBAGE' => 4][strtoupper((string) $invoice->billing_type)] ?? 9;

        return sprintf('%010d-%d', $invoice->due_date?->timestamp ?? 0, $rank);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function joinNames(array $names): string
    {
        if (count($names) <= 1) {
            return $names[0] ?? 'bill';
        }

        $last = array_pop($names);

        return implode(', ', $names).' and '.$last;
    }

    private function formatKes($amount): string
    {
        return 'KSh '.number_format((float) $amount, 2);
    }

    private function invoicePeriod(Invoice $invoice): string
    {
        if (! $invoice->period_month || ! $invoice->period_year) {
            return 'Not specified';
        }

        return date('F Y', mktime(0, 0, 0, (int) $invoice->period_month, 1, (int) $invoice->period_year));
    }
}
