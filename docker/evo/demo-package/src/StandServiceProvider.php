<?php

namespace EvoSaasDemo;

use EvolutionCMS\ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/**
 * The stand's own glue:
 *
 * - `saasAccountNav`: the header's sign-in link or the reader's name and level (aPaywall), and the cart link;
 * - the confirmation mail of a Free sign-up and its link (SignupConfirmation);
 * - trusted test checkouts: the store orders of the stand's test readers are test orders
 *   (`sCommerce.ResolveCheckoutContext`, TestUsers), paid on the local Stripe mock;
 * - the Site and Store helpers the Latte templates call, and a sign-out link for readers.
 *
 * The snippet depends on the reader, so templates call it uncached only ([!...!] through aLatteX's
 * evoUncachedSnippet), like aPaywall's own snippets, and cacheable pages stay the same for everyone.
 */
final class StandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Site::class, static fn () => new Site());
        $this->app->singleton(Store::class, static fn () => new Store());
    }

    public function boot(): void
    {
        $this->addSnippet('saasAccountNav', static function (): string {
            $reader = app(Site::class)->reader();
            $count = class_exists(\Seiger\sCommerce\Facades\sCart::class) ? app(Store::class)->cartCount() : 0;
            $cart = '<a class="tool tool--cart" href="/cart/">Cart <span class="count" data-cart-count>' . $count . '</span></a> ';
            if ($reader === null) {
                return $cart . '<a class="tool" href="/login/">Sign in</a> <a class="tool tool--join" href="/register/">Join free</a>';
            }
            $name = htmlspecialchars($reader['name'] !== '' ? $reader['name'] : $reader['email'], ENT_QUOTES, 'UTF-8');
            $tier = '<span class="tier tier--' . htmlspecialchars($reader['level'], ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($reader['label'], ENT_QUOTES, 'UTF-8') . '</span>';

            return $cart . '<a class="tool" href="/account/">' . $name . ' ' . $tier . '</a>'
                . ' <a class="tool" href="/saas/logout">Sign out</a>';
        });

        // Registered once every provider booted, so it runs after aPaywall's own rules listener (CheckoutRules).
        $this->app->booted(static function (): void {
            Event::listen('sCommerce.CheckoutValidationRules', static function ($payload): void {
                if (is_array($payload) && is_array($payload['rules'] ?? null)) {
                    // `rules` is a reference into sCommerce.
                    $payload['rules'] = CheckoutRules::optionalWaiver($payload['rules'],
                        (string) config('cms.settings.aPaywall.withdrawal.field', 'paywall_withdrawal_waiver'));
                }
            });
        });

        Event::listen('sCommerce.ResolveCheckoutContext', static function (array $payload): void {
            $email = TestUsers::emailOf((int) ($payload['context']['actorId'] ?? 0));
            if ($email !== null) {
                $payload['context']['environment'] = 'test';
                $payload['context']['testRecipients'] = [$email];
            }
        });

        Event::listen('evolution.OnUserFormSave', static function (array $params): void {
            if (!SignupConfirmation::applies((string) ($params['mode'] ?? ''), request()->path())) {
                return;
            }
            $user = \UserManager::getVerifiedKey(['id' => (int) $params['userid']]);
            $mail = SignupConfirmation::mail((string) evo()->getConfig('site_name'),
                SignupConfirmation::link((string) evo()->getConfig('site_url'), (string) $user->username, (string) $user->verified_key));
            evo()->sendmail(['from' => evo()->getConfig('site_name') . '<' . evo()->getConfig('emailsender') . '>',
                'to' => (string) $params['useremail'], 'subject' => $mail['subject'], 'body' => $mail['body'], 'type' => 'text/html']);
        });

        Route::middleware('web')->get(SignupConfirmation::ROUTE, static function () {
            try {
                \UserManager::verified(['username' => (string) request()->query('user'), 'verified_key' => (string) request()->query('key')]);
                $confirmed = 1;
            } catch (\Throwable) {
                $confirmed = 0;
            }

            // away(): redirect() would drop the trailing slash of the friendly URL.
            return redirect()->away(rtrim((string) evo()->getConfig('site_url'), '/') . '/login/?confirmed=' . $confirmed);
        });

        Route::middleware('web')->get('saas/logout', static function () {
            if (evo()->getLoginUserID('web')) {
                \UserManager::logout(['context' => 'web']);
            }

            return redirect('/');
        });
    }
}
