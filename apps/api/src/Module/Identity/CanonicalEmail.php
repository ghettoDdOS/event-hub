<?php

declare(strict_types=1);

namespace App\Module\Identity;

final readonly class CanonicalEmail
{
    private const string DOT_ATOM = '~\A[A-Za-z0-9!#$%&\x27*+/=?^_`{|}\x7E\x{80}-\x{10FFFF}-]++(?:\.[A-Za-z0-9!#$%&\x27*+/=?^_`{|}\x7E\x{80}-\x{10FFFF}-]++)*\z~u';

    private function __construct(public string $deliveryAddress, public string $comparisonKey)
    {
    }

    public static function fromInput(#[\SensitiveParameter] string $input): self
    {
        if (\strlen($input) > 2048 || !mb_check_encoding($input, 'UTF-8') || mb_strlen($input, 'UTF-8') > 512) {
            throw self::invalid();
        }

        $mailbox = trim($input, " \t");
        if (1 !== substr_count($mailbox, '@') || 0 !== preg_match('/[\p{Z}\p{Cc}\x{FEFF}]/u', $mailbox)) {
            throw self::invalid();
        }

        [$local, $submittedDomain] = explode('@', $mailbox);
        if (\strlen($local) > 64 || 1 !== preg_match(self::DOT_ATOM, $local) || '' === $submittedDomain) {
            throw self::invalid();
        }

        $domain = idn_to_ascii(
            $submittedDomain,
            \IDNA_NONTRANSITIONAL_TO_ASCII | \IDNA_USE_STD3_RULES | \IDNA_CHECK_BIDI | \IDNA_CHECK_CONTEXTJ,
            \INTL_IDNA_VARIANT_UTS46,
        );
        if (false === $domain
            || 1 !== preg_match('/\A[a-z0-9-]{1,63}(?:\.[a-z0-9-]{1,63})+\z/i', $domain)
            || false !== filter_var($domain, \FILTER_VALIDATE_IP)) {
            throw self::invalid();
        }

        $suffix = '@'.strtolower($domain);
        $deliveryAddress = $local.$suffix;
        if (\strlen($deliveryAddress) > 254) {
            throw self::invalid();
        }

        $foldedLocal = mb_convert_case(self::nfc($local), \MB_CASE_FOLD, 'UTF-8');

        return new self($deliveryAddress, self::nfc($foldedLocal).$suffix);
    }

    private static function nfc(#[\SensitiveParameter] string $value): string
    {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
        if (!\is_string($normalized)) {
            throw new \RuntimeException('E-mail normalization failed.');
        }

        return $normalized;
    }

    private static function invalid(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('Invalid e-mail address.');
    }
}
