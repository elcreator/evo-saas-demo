<?php

namespace EvoSaasDemo;

use Illuminate\Support\Facades\DB;

/**
 * Read model for the Latte templates (views/site-*.latte): plain arrays, so the templates hold
 * markup only. Nothing here depends on the reader, so cacheable pages may call it; everything
 * that does (tier, name, ads) goes through the uncached snippets of StandServiceProvider.
 */
final class Site
{
    /** A page of the site by alias (the seed's natural key). */
    public function url(string $alias): string
    {
        $id = (int) DB::table('site_content')->where('alias', $alias)->where('deleted', 0)->value('id');

        return $id > 0 ? (string) evo()->makeUrl($id) : '/';
    }

    /** @return list<array{id: int, title: string, url: string, intro: string, access: string}> the sections of the start page */
    public function sections(): array
    {
        return $this->children((int) evo()->getConfig('site_start'), ['site-section']);
    }

    /** @return list<array{id: int, title: string, url: string, intro: string, access: string, cover: string}> articles, courses or lessons */
    public function children(int $parent, array $templates = ['site-article', 'site-course', 'site-lesson']): array
    {
        $templateIds = DB::table('site_templates')->whereIn('templatealias', $templates)->pluck('id')->all();

        // Private documents are listed too, with their tier: the listing shows the title and the
        // intro only, never the text, and does not depend on who reads it.
        return DB::table('site_content')->where('parent', $parent)->where('published', 1)->where('deleted', 0)
            ->whereIn('template', $templateIds)->orderBy('menuindex')->get(['id', 'pagetitle', 'introtext', 'alias'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'title' => (string) $d->pagetitle, 'url' => (string) evo()->makeUrl($d->id),
                'intro' => (string) $d->introtext, 'access' => $this->access((int) $d->id),
                'cover' => '/assets/site/covers/' . $d->alias . '.jpg'])->all();
    }

    /** The `access_level` TV of a document: free, silver or gold. */
    public function access(int $documentId): string
    {
        $value = DB::table('site_tmplvar_contentvalues')
            ->join('site_tmplvars', 'site_tmplvars.id', '=', 'site_tmplvar_contentvalues.tmplvarid')
            ->where('site_tmplvars.name', 'access_level')->where('site_tmplvar_contentvalues.contentid', $documentId)
            ->value('site_tmplvar_contentvalues.value');

        return in_array($value, ['silver', 'gold'], true) ? $value : 'free';
    }

    public function accessLabel(string $access): string
    {
        return match ($access) {
            'silver' => 'Silver and Gold',
            'gold' => 'Gold',
            default => 'Free',
        };
    }

    /** @return array{id: int, title: string, url: string, access: string}|null the page a visitor was refused (core: $_REQUEST['refurl']) */
    public function refusedPage(): ?array
    {
        $id = (int) ($_REQUEST['refurl'] ?? 0);
        $title = $id > 0 ? DB::table('site_content')->where('id', $id)->value('pagetitle') : null;

        return $title === null ? null
            : ['id' => $id, 'title' => (string) $title, 'url' => (string) evo()->makeUrl($id), 'access' => $this->access($id)];
    }

    /** A same-site path to return to after signing in, from ?return= or the refused page. */
    public function returnPath(): string
    {
        $refused = $this->refusedPage();
        $path = $refused['url'] ?? (string) ($_GET['return'] ?? '/account/');

        return preg_match('~^/(?!/)[^\s\\\\]*$~', $path) ? $path : '/account/';
    }

    /** The outcome of a sign-up confirmation link (?confirmed=1|0 on the sign-in page), or null. */
    public function confirmed(): ?bool
    {
        $value = $_GET['confirmed'] ?? null;

        return $value === null ? null : $value === '1';
    }

    /** @return list<array{key: string, name: string, monthly: string, yearly: string, benefits: list<string>, ads: bool}> */
    public function plans(): array
    {
        $plans = [];
        foreach (Tiers::PLANS as $key => $plan) {
            $plans[] = ['key' => $key, 'name' => $plan['name'], 'monthly' => Tiers::price($plan['monthly']),
                'yearly' => Tiers::price($plan['yearly']), 'benefits' => $plan['benefits'], 'ads' => Tiers::seesAds($key)];
        }

        return $plans;
    }

    public function currency(): string
    {
        return Tiers::CURRENCY;
    }

    public function vatRate(): int
    {
        return Tiers::VAT_RATE;
    }

    /** @return array{name: string, email: string, level: string}|null the signed-in reader (uncached pages only) */
    public function reader(): ?array
    {
        $id = (int) evo()->getLoginUserID('web');
        if ($id < 1) {
            return null;
        }
        $attributes = DB::table('user_attributes')->where('internalKey', $id)->first(['fullname', 'email']);

        return ['name' => (string) ($attributes->fullname ?? ''), 'email' => (string) ($attributes->email ?? ''),
            'level' => Membership::level($id)];
    }
}
