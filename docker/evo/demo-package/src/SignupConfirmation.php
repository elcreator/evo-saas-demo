<?php

namespace EvoSaasDemo;

/**
 * The confirmation mail of a Free sign-up. aSocialAuth creates password accounts unverified and
 * leaves the mail to the site ("send your own confirmation mail off the OnUserFormSave event"); the
 * core refuses to sign in an unverified user. The key and the check are the core's own
 * (\UserManager::getVerifiedKey and ::verified); this class only builds the mail.
 */
final class SignupConfirmation
{
    public const ROUTE = 'saas/confirm';

    /** Only accounts created by the sign-up form, not users a manager adds. */
    public static function applies(string $mode, string $path): bool
    {
        return $mode === 'new' && trim($path, '/') === 'asocialauth/credentials/register';
    }

    public static function link(string $siteUrl, string $username, string $key): string
    {
        return rtrim($siteUrl, '/') . '/' . self::ROUTE . '?' . http_build_query(['user' => $username, 'key' => $key]);
    }

    /** @return array{subject: string, body: string} */
    public static function mail(string $siteName, string $link): array
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return ['subject' => "Confirm your $siteName account",
            'body' => '<p>Welcome to ' . $e($siteName) . '! Your Free account is ready once you confirm this address:</p>'
                . '<p><a href="' . $e($link) . '">Confirm my e-mail address</a></p>'
                . '<p><small>You did not sign up? Ignore this mail and nothing happens.</small></p>'];
    }
}
