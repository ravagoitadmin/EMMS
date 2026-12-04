<?php

namespace App\Services\WorkOrders;

use App\Mail\WorkOrderUpdateMail;
use App\Models\AppUser;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Keeps the emails of a work order in one thread. The assignment email starts it (its Message-ID is
 * rootMessageId()); every update added afterwards, in EMS or by replying to the email, is sent into it to the
 * people on the work order, who can reply in turn. Their replies are read back by work-orders:sync-google-replies.
 */
class WorkOrderThread
{
    /** Message-ID of the assignment email, which every update email refers to. */
    public static function rootMessageId(WorkOrder $workOrder): string
    {
        return "wo-{$workOrder->wo_id}@".self::messageIdDomain();
    }

    public static function updateMessageId(WorkOrderLogUpdate $update): string
    {
        return "wou-{$update->wolu_id}@".self::messageIdDomain();
    }

    /**
     * Who gets the updates: the active assigned technicians and the manager responsible for the work order (the
     * manager who created it or, for a requester's work order, the manager who assigned it), never the author of the
     * update or the work order mailbox itself.
     *
     * @return Collection<int, AppUser>
     */
    public function recipients(WorkOrder $workOrder, ?AppUser $author = null): Collection
    {
        $workOrder->loadMissing(['workers', 'createdBy']);

        $excludedEmails = collect([
            $author?->user_email,
            config('work_orders.gmail_account_email'),
            config('work_orders.reply_to_address'),
        ])->filter()->map(fn (string $email): string => Str::lower(trim($email)))->all();

        return collect($workOrder->workers->all())
            ->push($this->responsibleManager($workOrder))
            ->filter(fn (?AppUser $user): bool => $user !== null && $user->is_active && filled($user->user_email))
            ->reject(fn (AppUser $user): bool => $author !== null && $user->is($author))
            ->reject(fn (AppUser $user): bool => in_array(Str::lower(trim($user->user_email)), $excludedEmails, true))
            ->unique(fn (AppUser $user): string => Str::lower(trim($user->user_email)))
            ->values();
    }

    /**
     * Emails the update into the work order's thread once the surrounding transaction commits.
     *
     * @return Collection<int, AppUser> the people it is sent to
     */
    public function share(WorkOrderLogUpdate $update): Collection
    {
        $workOrder = $update->workOrder()->with(['workers', 'createdBy'])->first();

        if ($workOrder === null) {
            return collect();
        }

        $recipients = $this->recipients($workOrder, $update->by);

        if ($recipients->isEmpty()) {
            return $recipients;
        }

        $emails = $recipients->pluck('user_email')->map(fn (string $email): string => trim($email));

        Mail::to($emails->first())
            ->cc($emails->slice(1)->values()->all())
            ->queue((new WorkOrderUpdateMail($update))->afterCommit());

        return $recipients;
    }

    /** "Ana Reyes and Ben Cruz", for the confirmation shown to the author. */
    public static function names(Collection $recipients): string
    {
        $names = $recipients
            ->map(fn (AppUser $user): string => trim("{$user->user_fname} {$user->user_lname}") ?: (string) $user->user_email)
            ->values();

        return $names->count() > 1
            ? $names->slice(0, -1)->implode(', ').' and '.$names->last()
            : (string) $names->first();
    }

    private function responsibleManager(WorkOrder $workOrder): ?AppUser
    {
        $creator = $workOrder->createdBy;

        if ($creator !== null && $creator->hasRole(['manager', 'super_admin'])) {
            return $creator;
        }

        return $workOrder->logs()
            ->where('wol_a_id', 'as')
            ->whereNotNull('wol_by')
            ->latest('wol_id')
            ->first()
            ?->by;
    }

    private static function messageIdDomain(): string
    {
        $from = (string) config('mail.from.address');

        if (str_contains($from, '@')) {
            return Str::lower(Str::afterLast($from, '@'));
        }

        return parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'emms.local';
    }
}
