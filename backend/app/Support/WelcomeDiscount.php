<?php

namespace App\Support;

use App\Mail\WelcomeDiscountMail;
use App\Models\AccountDeletion;
use App\Models\Discount;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Codice sconto di benvenuto: quando un cliente verifica l'email gli creiamo un codice personale e
 * glielo mandiamo per email. Vale solo per il suo account, una volta sola, entro la scadenza (vedi
 * Discount::errorFor()). Attivo/spento, percentuale e giorni li sceglie l'admin dal pannello
 * (Sconti → Codici di benvenuto → Impostazioni); i default sono in config/shop.php.
 */
class WelcomeDiscount
{
    /** Senza O/0, I/1: il codice si copia a mano e non deve confondere. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function enabled(): bool
    {
        return (bool) Setting::get('welcome_discount.enabled', true);
    }

    public static function percent(): int
    {
        return (int) Setting::get('welcome_discount.percent', (int) config('shop.welcome_discount_percent'));
    }

    public static function days(): int
    {
        return (int) Setting::get('welcome_discount.days', (int) config('shop.welcome_discount_days'));
    }

    /** Salva le impostazioni scelte dall'admin. Valgono per i codici creati da adesso in poi. */
    public static function saveSettings(bool $enabled, int $percent, int $days): void
    {
        Setting::set('welcome_discount.enabled', $enabled);
        Setting::set('welcome_discount.percent', $percent);
        Setting::set('welcome_discount.days', $days);
    }

    /**
     * Fa scadere adesso i codici di benvenuto ancora da usare. Si fanno scadere (non si disattivano):
     * un codice disattivato toglierebbe lo sconto anche agli ordini già fatti al primo ricalcolo del
     * totale (Order::calculateDiscountAmount()), mentre scaduto blocca solo i nuovi ordini.
     * Toglie anche le notifiche di benvenuto dalla campanella di quei clienti (mostrano codice e vecchia
     * scadenza). Le email già inviate non si possono ritirare. Restituisce quanti codici sono stati chiusi.
     */
    public static function expireUnused(): int
    {
        $codes = Discount::welcome()
            ->unused()
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));

        $userIds = (clone $codes)->whereNotNull('user_id')->pluck('user_id');
        $expired = $codes->update(['ends_at' => now()]);

        if ($userIds->isNotEmpty()) {
            DB::table('notifications')
                ->where('type', SiteNotifier::TYPE)
                ->where('notifiable_type', User::class)
                ->whereIn('notifiable_id', $userIds)
                ->where('data', 'like', '%"kind":"welcome"%')
                ->delete();
        }

        return $expired;
    }

    /**
     * Crea il codice e manda l'email. Una sola volta per account: se esiste già (secondo clic sul
     * link, utente che si riverifica) non fa nulla e restituisce null. Lo staff non lo riceve, e
     * nessuno lo riceve se l'admin ha spento il codice di benvenuto.
     */
    public static function issueFor(User $user): ?Discount
    {
        if (! self::enabled()) {
            return null;
        }

        if ($user->is_admin || Discount::where('user_id', $user->id)->where('kind', Discount::KIND_WELCOME)->exists()) {
            return null;
        }

        // Chi si era già eliminato un account con questa email dopo aver ricevuto il codice non lo riceve
        // una seconda volta (registro AccountDeletion, tenuto per shop.deletion_log_months mesi).
        if (AccountDeletion::hadWelcomeCode($user->email)) {
            return null;
        }

        $percent = self::percent();
        $days = self::days();

        try {
            $discount = Discount::create([
                'code' => self::newCode(),
                'kind' => Discount::KIND_WELCOME,
                'user_id' => $user->id,
                'description' => "Codice di benvenuto di {$user->name}",
                'type' => 'percentuale',
                'value' => $percent,
                'starts_at' => now(),
                'ends_at' => now()->addDays($days),
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;   // due verifiche quasi insieme: l'altra ha già creato il codice
        }

        // Un problema con la posta non deve mai bloccare la verifica dell'email: il codice esiste
        // comunque (l'admin lo vede senza «email inviata» nella scheda dei codici di benvenuto).
        try {
            Mail::to($user->email)->send(new WelcomeDiscountMail($user, $discount));
            $discount->forceFill(['emailed_at' => now()])->save();
        } catch (Throwable $e) {
            report($e);
        }

        // Anche nella campanella del sito: se l'email finisce nello spam il codice si rivede da lì.
        SiteNotifier::toUser(
            $user,
            'welcome',
            "Benvenuto! Il tuo sconto del {$percent}%",
            "Il tuo codice è {$discount->code}: vale fino al ".$discount->ends_at->locale('it')->translatedFormat('j F Y').', una sola volta, al momento dell\'ordine.',
            '/',
        );

        return $discount;
    }

    private static function newCode(): string
    {
        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = 'BENVENUTO-'.$suffix;
        } while (Discount::where('code', $code)->exists());

        return $code;
    }
}
