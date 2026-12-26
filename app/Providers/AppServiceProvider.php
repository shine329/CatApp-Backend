<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Models\Review;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Models\Message;
use App\Modules\Comms\Models\MessageTemplate;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Sms\LogSmsGateway;
use App\Modules\Identity\Sms\Msg91SmsGateway;
use App\Modules\Identity\Sms\SmsGateway;
use App\Modules\Notifications\Push\FcmSender;
use App\Modules\Notifications\Push\PushSender;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Quotations\Models\CommissionRule;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Sourcing\Models\QuotationRequest;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PushSender::class, function (): PushSender {
            $key = config('catapp.push.firebase_service_account');

            return new FcmSender(is_string($key) ? $key : null);
        });

        $this->app->singleton(SmsGateway::class, function (): SmsGateway {
            return match (config('catapp.sms.driver')) {
                'log' => new LogSmsGateway,
                'msg91' => new Msg91SmsGateway(
                    (string) config('catapp.sms.msg91.auth_key'),
                    (array) config('catapp.sms.msg91.templates'),
                    (string) config('catapp.sms.msg91.endpoint'),
                    (int) config('catapp.sms.msg91.timeout_seconds'),
                ),
                default => throw new RuntimeException('Unknown SMS driver: '.var_export(config('catapp.sms.driver'), true)),
            };
        });
    }

    public function boot(): void
    {
        // Every module keeps its own migrations in Modules/<Name>/Database/Migrations.
        $this->loadMigrationsFrom(glob(app_path('Modules/*/Database/Migrations'), GLOB_ONLYDIR) ?: []);

        // Hosted behind a TLS-terminating proxy (Railway): trust its X-Forwarded-*
        // headers so URLs, signed links and client IPs are right. Unset locally.
        $trustedProxies = config('catapp.trusted_proxies');
        if (is_string($trustedProxies) && $trustedProxies !== '') {
            TrustProxies::at($trustedProxies === '*' ? '*' : explode(',', $trustedProxies));
        }

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Relation::enforceMorphMap([
            'user' => User::class,
            'customer_account' => CustomerAccount::class,
            'attachment' => Attachment::class,
            // M1 modules (class names fixed here so parallel module work never edits this file).
            'customer' => 'App\Modules\Customers\Models\Customer',
            'service_partner' => 'App\Modules\Partners\Models\ServicePartner',
            'event' => 'App\Modules\Events\Models\Event',
            'service_request' => 'App\Modules\Events\Models\ServiceRequest',
            // M2 modules (spec § 1.4).
            'quotation_request' => QuotationRequest::class,
            'quotation' => Quotation::class,
            'commission_rule' => CommissionRule::class,
            'proposal' => Proposal::class,
            'customer_decision' => CustomerDecision::class,
            // M3 (Bookings).
            'booking' => Booking::class,
            'booking_change_request' => BookingChangeRequest::class,
            'review' => Review::class,
            // M4 (Comms).
            'conversation' => Conversation::class,
            'message' => Message::class,
            'message_template' => MessageTemplate::class,
        ]);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        // Tokens of a revoked device stop working at once.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }

            return $token->device_id === null || $token->device()->whereNull('revoked_at')->exists();
        });

        $this->rateLimits();
    }

    /** Design § 8 (abuse). OTP limits live in RequestCustomerOtp. */
    private function rateLimits(): void
    {
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by(self::actorKey($r)));
        RateLimiter::for('public', fn (Request $r) => Limit::perMinute(60)->by('ip:'.$r->ip()));
        RateLimiter::for('console-login', fn (Request $r) => Limit::perMinute(5)->by(mb_strtolower((string) $r->input('email', '')).'|'.$r->ip()));
        RateLimiter::for('console-mfa', fn (Request $r) => Limit::perMinute(10)->by((string) $r->input('challengeId', '').'|'.$r->ip()));
        RateLimiter::for('uploads', fn (Request $r) => Limit::perHour(30)->by(self::actorKey($r)));
        RateLimiter::for('public-uploads', fn (Request $r) => Limit::perHour(10)->by('ip:'.$r->ip()));
    }

    private static function actorKey(Request $request): string
    {
        $user = $request->user();

        return $user !== null ? class_basename($user).':'.(string) $user->getAuthIdentifier() : 'ip:'.$request->ip();
    }
}
