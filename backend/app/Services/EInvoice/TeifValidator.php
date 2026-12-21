<?php

namespace App\Services\EInvoice;

use DOMDocument;
use DOMXPath;

/**
 * Checks a TEIF document against TTN's own schema (resources/teif, unmodified).
 *
 * That schema is written in XSD 1.1 and PHP's libxml only reads 1.0. So the
 * 1.1 parts are taken out in memory before validating, and their rules (the
 * identifier formats and the document number) are checked here instead.
 */
class TeifValidator
{
    private const XS = 'http://www.w3.org/2001/XMLSchema';

    private static ?string $schema = null;

    /** 13 characters, or the 8-character short form (number + key). */
    public static function isMatricule(string $id): bool
    {
        return (bool) preg_match('/^\d{7}[ABCDEFGHJKLMNPQRSTVWXYZ]([ABDNP][CMNPE]\d{3})?$/', $id);
    }

    /** @return string[] errors, empty when valid */
    public static function errors(string $xml): array
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $errors = [];
        if (! $doc->loadXML($xml, LIBXML_NONET)) {
            $errors[] = 'The file is not valid XML.';
        } else {
            // The schema describes the document before signature.
            foreach (iterator_to_array($doc->getElementsByTagNameNS(XadesSigner::DS, 'Signature')) as $s) {
                $s->parentNode->removeChild($s);
            }
            if (! $doc->schemaValidateSource(self::schema())) {
                foreach (libxml_get_errors() as $e) {
                    $errors[] = trim($e->message);
                }
            }
            $errors = array_merge($errors, self::rules($doc));
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_unique($errors));
    }

    private static function schema(): string
    {
        if (self::$schema) {
            return self::$schema;
        }
        $xsd = new DOMDocument;
        $xsd->load(resource_path('teif/teif-1.8.9.xsd'), LIBXML_NONET);
        $xp = new DOMXPath($xsd);
        $xp->registerNamespace('xs', self::XS);
        // Supplier and other partners share the same structure; only their 1.1 rules differed.
        foreach ($xp->query('//xs:element[xs:alternative]') as $el) {
            $el->setAttribute('type', 'PartDetailType');
        }
        // The xmldsig import is a remote address this unsigned schema never uses.
        foreach (iterator_to_array($xp->query('//xs:alternative | //xs:assert | //xs:assertion | //xs:import')) as $node) {
            $node->parentNode->removeChild($node);
        }

        return self::$schema = $xsd->saveXML();
    }

    private static function rules(DOMDocument $doc): array
    {
        $errors = [];
        $xp = new DOMXPath($doc);
        foreach ($xp->query('//MessageSenderIdentifier | //MessageRecieverIdentifier | //PartnerIdentifier') as $id) {
            $v = $id->textContent;
            $ok = match ($id->getAttribute('type')) {
                'I-01' => self::isMatricule($v),
                'I-02' => (bool) preg_match('/^\d{8}$/', $v),
                'I-03' => (bool) preg_match('/^\d{9}$/', $v),
                'I-04' => (bool) preg_match('/^[A-Za-z0-9]{1,30}$/', $v),
                default => false,
            };
            if (! $ok) {
                $errors[] = "{$id->nodeName}: '{$v}' is not a valid identifier.";
            }
        }
        $number = $xp->evaluate('string(//Bgm/DocumentIdentifier)');
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,29}$/', $number)) {
            $errors[] = "DocumentIdentifier: '{$number}' may only hold letters, digits, dots, dashes and underscores (30 at most).";
        }

        // Totals must agree with the lines and with each other.
        $moa = fn (string $path, string $code) => array_sum(array_map(fn ($n) => (float) $n->textContent,
            iterator_to_array($xp->query("{$path}//Moa[@amountTypeCode='{$code}']/Amount"))));
        $gap = fn (float $a, float $b) => abs($a - $b) > 0.0005;
        $net = $moa('//InvoiceMoa', 'I-176');
        if ($gap($net, $moa('//LinSection/Lin/LinMoa', 'I-171'))) {
            $errors[] = 'Total HT differs from the sum of the lines.';
        }
        if ($gap($moa('//InvoiceMoa', 'I-180'), $net + $moa('//InvoiceTax', 'I-178'))) {
            $errors[] = 'Total TTC differs from HT plus taxes.';
        }

        return $errors;
    }
}
