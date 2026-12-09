<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /**
     * Send notification to a user.
     *
     * Which channels fire comes from the user's preference row for the
     * notification's category (order, inventory, …), falling back to an
     * 'all' row. The preferences screen saves per-category rows, so reading
     * only 'all' — as this used to — meant switching a category off did
     * nothing. With no row at all, the in-app feed is on and the rest off.
     *
     * $channels, when given, overrides the preferences: an admin sending a
     * message by hand picks the channels explicitly.
     *
     * Returns null when the in-app channel is off, since no row is stored.
     */
    public function sendToUser($userId, $title, $message, $type = 'info', array $data = [], ?array $channels = null): ?Notification
    {
        $preference = $this->preferenceFor($userId, $type);

        $wants = function (string $channel, bool $default) use ($channels, $preference): bool {
            if ($channels !== null) {
                return in_array($channel, $channels, true);
            }

            return $preference ? (bool) $preference->{$channel . '_enabled'} : $default;
        };

        $notification = null;

        if ($wants('in_app', true)) {
            $notification = Notification::create([
                'user_id' => $userId,
                'title' => $title,
                'message' => $message,
                'type' => $type,
                'data' => $data,
            ]);
        }

        if ($wants('email', false)) {
            $this->sendEmail($userId, $title, $message, $data);
        }

        if ($wants('sms', false)) {
            $this->sendSms($userId, $message);
        }

        if ($wants('push', false)) {
            $this->sendPushNotification($userId, $title, $message, $data);
        }

        return $notification;
    }

    /**
     * Send notification to multiple users. Returns only the notifications
     * actually stored (users who switched the category off are skipped).
     */
    public function sendToUsers(array $userIds, $title, $message, $type = 'info', array $data = [], ?array $channels = null): array
    {
        $notifications = [];

        foreach ($userIds as $userId) {
            $notification = $this->sendToUser($userId, $title, $message, $type, $data, $channels);
            if ($notification) {
                $notifications[] = $notification;
            }
        }

        return $notifications;
    }

    /**
     * The preference row that governs a notification of this type: the
     * category's own row first, then the user's 'all' row.
     */
    protected function preferenceFor($userId, string $type): ?NotificationPreference
    {
        return NotificationPreference::where('user_id', $userId)
            ->whereIn('notification_type', [Notification::categoryFor($type), NotificationPreference::TYPE_ALL])
            ->orderByRaw("notification_type = ?", [NotificationPreference::TYPE_ALL])
            ->first();
    }

    /**
     * Raise a recurring operational alert (low stock, pending orders, …) for
     * every admin without piling up copies.
     *
     * The hourly scan used to create a fresh notification every run, so one
     * unresolved shortage became 24 unread items a day per admin. Now each
     * alert has a key, and per admin:
     *  - an unread alert with that key is refreshed in place (new figures,
     *    no new row, no new chime);
     *  - once read, it is raised again only after $remindAfterHours, as a
     *    reminder that the problem is still there.
     *
     * Returns how many new notifications were stored.
     */
    public function raiseAlert(string $key, string $title, string $message, string $type, array $data = [], int $remindAfterHours = 24): int
    {
        $data['alert_key'] = $key;
        $stored = 0;

        foreach ($this->adminIds() as $userId) {
            $latest = Notification::where('user_id', $userId)
                ->where('data->alert_key', $key)
                ->latest('id')
                ->first();

            if ($latest && !$latest->is_read) {
                $latest->update(['title' => $title, 'message' => $message, 'data' => $data]);
                continue;
            }

            if ($latest && $latest->read_at && $latest->read_at->gt(now()->subHours($remindAfterHours))) {
                continue;
            }

            if ($this->sendToUser($userId, $title, $message, $type, $data)) {
                $stored++;
            }
        }

        return $stored;
    }

    /**
     * The condition behind an alert has cleared (stock replenished, orders
     * confirmed): mark its still-unread notifications read so the badge
     * stops counting a problem that no longer exists.
     */
    public function resolveAlert(string $key): int
    {
        return Notification::where('data->alert_key', $key)
            ->unread()
            ->update(['is_read' => true, 'read_at' => now()]);
    }

    /**
     * Send email notification
     */
    public function sendEmail($userId, $subject, $message, array $data = []): bool
    {
        try {
            $user = User::find($userId);
            if (!$user || !$user->email) {
                return false;
            }

            Mail::raw($message, function ($mail) use ($user, $subject) {
                $mail->to($user->email)
                    ->subject($subject);
            });

            return true;
        } catch (\Exception $e) {
            Log::error("Failed to send email to user {$userId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send SMS notification
     */
    protected function sendSms($userId, $message): bool
    {
        try {
            $user = User::find($userId);
            if (!$user || !$user->phone) {
                return false;
            }

            // Integrate with SMS service (Twilio, etc.)
            // For now, just log
            Log::info("SMS to {$user->phone}: {$message}");

            return true;
        } catch (\Exception $e) {
            Log::error("Failed to send SMS to user {$userId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send push notification
     */
    protected function sendPushNotification($userId, $title, $message, array $data = []): bool
    {
        try {
            // Integrate with push notification service (Firebase, OneSignal, etc.)
            // For now, just log
            Log::info("Push notification to user {$userId}: {$title} - {$message}");

            return true;
        } catch (\Exception $e) {
            Log::error("Failed to send push notification to user {$userId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Mark notification as read
     */
    public function markAsRead($notificationId): bool
    {
        $notification = Notification::find($notificationId);
        if (!$notification) {
            return false;
        }

        $notification->markAsRead();
        return true;
    }

    /**
     * Mark all notifications as read for user
     */
    public function markAllAsRead($userId): int
    {
        return Notification::where('user_id', $userId)
            ->unread()
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
    }

    /**
     * Get unread count for user
     */
    public function getUnreadCount($userId): int
    {
        return Notification::where('user_id', $userId)
            ->unread()
            ->count();
    }

    /**
     * Delete old notifications that have been read. Unread ones are kept
     * however old: nobody has seen them yet.
     */
    public function deleteOldNotifications($days = 90): int
    {
        return Notification::read()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();
    }

    public function adminIds(): array
    {
        return User::whereHas('roles', function ($q) {
            $q->whereIn('name', ['admin', 'master']);
        })->orWhere('id', 1)->pluck('id')->unique()->all();
    }

    /**
     * Update user notification preferences
     */
    public function updatePreferences($userId, array $preferences): NotificationPreference
    {
        return NotificationPreference::updateOrCreate(
            [
                'user_id' => $userId,
                'notification_type' => $preferences['notification_type'] ?? 'all',
            ],
            $preferences
        );
    }
}
