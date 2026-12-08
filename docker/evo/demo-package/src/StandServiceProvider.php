<?php

namespace EvoSaasDemo;

use EvolutionCMS\ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/**
 * The stand's own glue:
 *
 * - `saasAdSlot` (&slot=`top|inline|sidebar`): a house ad for visitors and Free readers, nothing for
 *   paid tiers (AdSlot; a temporary stand helper until aPaywall);
 * - `saasAccountNav`: the header's sign-in link or the reader's name and tier;
 * - the confirmation mail of a Free sign-up and its link (SignupConfirmation);
 * - the Site helper the Latte templates call, and a sign-out link for readers.
 *
 * Both snippets depend on the reader, so templates call them uncached only ([!...!] through
 * aLatteX's evoUncachedSnippet), and cacheable pages stay the same for everyone.
 */
final class StandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Site::class, static fn () => new Site());
    }

    public function boot(): void
    {
        $this->addSnippet('saasAdSlot', static fn ($params = []) => AdSlot::render(Membership::currentLevel(),
            (string) (is_array($params) ? ($params['slot'] ?? '') : '')));

        $this->addSnippet('saasAccountNav', static function (): string {
            $reader = app(Site::class)->reader();
            if ($reader === null) {
                return '<a class="tool" href="/login/">Sign in</a> <a class="tool tool--join" href="/register/">Join free</a>';
            }
            $name = htmlspecialchars($reader['name'] !== '' ? $reader['name'] : $reader['email'], ENT_QUOTES, 'UTF-8');
            $tier = Tiers::PLANS[$reader['level']]['name'] ?? 'Free';

            return '<a class="tool" href="/account/">' . $name . ' <span class="tier tier--' . $reader['level'] . '">' . $tier . '</span></a>'
                . ' <a class="tool" href="/saas/logout">Sign out</a>';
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
