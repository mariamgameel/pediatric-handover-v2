<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Doctor;
use App\Services\PushNotificationService;
use Illuminate\Console\Command;

class FirebaseTestPushCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'firebase:test-push
                            {doctor_id : The doctor_id whose registered devices should receive the test push}
                            {--title=Pediatric Handover Test : Notification title}
                            {--body=Firebase push notifications are connected and working! : Notification body}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send a test Firebase Cloud Messaging (FCM) push notification to a doctor\'s registered devices';

    public function handle(PushNotificationService $pushNotificationService): int
    {
        $doctorId = trim((string) $this->argument('doctor_id'));
        $doctor = Doctor::query()->where('doctor_id', $doctorId)->first();

        if ($doctor === null) {
            $this->error("No active doctor found with doctor_id [{$doctorId}].");

            return self::FAILURE;
        }

        $result = $pushNotificationService->sendTestNotification(
            doctor: $doctor,
            title: (string) $this->option('title'),
            body: (string) $this->option('body'),
        );

        if ($result['skipped_reason'] !== null) {
            $this->warn('Push notification skipped: ' . $result['skipped_reason']);

            return self::FAILURE;
        }

        $this->info("Sent: {$result['sent']}, Failed: {$result['failed']}, Invalid tokens removed: {$result['removed']}.");

        return $result['sent'] > 0 ? self::SUCCESS : self::FAILURE;
    }
}
