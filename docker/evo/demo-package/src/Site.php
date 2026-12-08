<?php

namespace EvoSaasDemo;

use Elcreator\aPaywall\Ads\AdSlots;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the Latte templates (views/site-*.latte): plain arrays, so the templates hold
 * markup only. Levels, the reader's level and ads come from aPaywall. Only reader(), opens() and
 * seesAds() depend on the reader: uncached pages only. Everything else may run on cacheable pages;
 * the article text and the ads there are uncached aPaywall snippets.
 */
final class Site
{
    /** A page of the site by alias (the seed's natural key). */
    public function url(string $alias): string
    {
        $id = $this->id($alias);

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

    /** @return list<array{code: string, label: string, groups: list<string>}> aPaywall's levels, lowest first */
    public function levels(): array
    {
        return array_map(static fn ($level) => ['code' => $level->code, 'label' => $level->label, 'groups' => $level->groups],
            paywall()->levels()->all());
    }

    /** The level code a document needs (aPaywall: its `access_level` TV, or the groups of a private document). */
    public function access(int $documentId): string
    {
        return paywall()->requiredLevel($documentId) ?? paywall()->levels()->highest()->code;
    }

    public function accessLabel(string $access): string
    {
        return Tiers::accessLabel($this->levels(), $access);
    }

    /** The id of a page by alias (the seed's natural key), 0 when there is none. */
    public function id(string $alias): int
    {
        return (int) DB::table('site_content')->where('alias', $alias)->where('deleted', 0)->value('id');
    }

    /** Whether the reader may read the page with this alias (uncached pages only). */
    public function opens(string $alias): bool
    {
        $id = $this->id($alias);

        return $id > 0 && paywall()->canRead($id);
    }

    /** Whether the reader gets the house ads (uncached pages only). */
    public function seesAds(): bool
    {
        return app(AdSlots::class)->seesAds();
    }

    /** @return array{id: int, title: string, url: string}|null the page a visitor was refused (core: $_REQUEST['refurl']) */
    public function refusedPage(): ?array
    {
        $id = (int) ($_REQUEST['refurl'] ?? 0);
        $title = $id > 0 ? DB::table('site_content')->where('id', $id)->value('pagetitle') : null;

        return $title === null ? null : ['id' => $id, 'title' => (string) $title, 'url' => (string) evo()->makeUrl($id)];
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

    /** @return list<array{key: string, name: string, monthly: string, yearly: string, benefits: list<string>, lowest: bool}> */
    public function plans(): array
    {
        return Tiers::plans($this->levels());
    }

    public function currency(): string
    {
        return Tiers::CURRENCY;
    }

    public function vatRate(): int
    {
        return Tiers::VAT_RATE;
    }

    /** @return array{name: string, email: string, level: string, label: string}|null the signed-in reader (uncached pages only) */
    public function reader(): ?array
    {
        $id = (int) evo()->getLoginUserID('web');
        if ($id < 1) {
            return null;
        }
        $attributes = DB::table('user_attributes')->where('internalKey', $id)->first(['fullname', 'email']);

        $level = paywall()->levelOf();

        return ['name' => (string) ($attributes->fullname ?? ''), 'email' => (string) ($attributes->email ?? ''),
            'level' => $level->code, 'label' => $level->label];
    }
}
