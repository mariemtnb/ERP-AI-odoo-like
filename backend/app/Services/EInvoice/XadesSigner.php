<?php

namespace App\Services\EInvoice;

use App\Exceptions\InvalidTransition;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * The supplier's signature on a TEIF file: enveloped XAdES-B, RSA-SHA256, as
 * described in TTN's "Spécifications techniques de la signature électronique"
 * v3.0 (29/05/2026).
 */
class XadesSigner
{
    public const DS = 'http://www.w3.org/2000/09/xmldsig#';
    public const XADES = 'http://uri.etsi.org/01903/v1.3.2#';
    private const EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
    private const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    private const XPATH = 'http://www.w3.org/TR/1999/REC-xpath-19991116';

    /** TTN's signature policy in force since 30/06/2025, and the SHA-256 of its PDF. */
    private const POLICY_OID = 'urn:2.16.788.1.2.1.3';
    private const POLICY_HASH = 'ZKLu5TojntPu+bUfZyjaEDvkYsAh7eyyV+Hf8nUSQEE=';
    private const POLICY_URL = 'https://www.tradenet.com.tn/Politique_Signature_Electronique_Tunisie_TradeNet.pdf';

    /** @param string[] $chain PEM certificates of the issuing authorities */
    public static function sign(string $xml, string $certPem, $key, array $chain = []): string
    {
        $doc = self::load($xml);
        if ($doc->getElementsByTagNameNS(self::DS, 'Signature')->length) {
            throw new InvalidTransition('This file is already signed.');
        }
        $der = self::der($certPem);
        $certs = implode('', array_map(fn ($c) => '<ds:X509Certificate>'.base64_encode(self::der($c)).'</ds:X509Certificate>', [$certPem, ...$chain]));
        $alg = fn (string $tag, string $uri) => "<ds:{$tag} Algorithm=\"{$uri}\"/>";
        $xpath = fn (string $expr) => '<ds:Transform Algorithm="'.self::XPATH."\"><ds:XPath>{$expr}</ds:XPath></ds:Transform>";
        $time = now()->utc()->format('Y-m-d\TH:i:s\Z');

        $sig = '<ds:Signature xmlns:ds="'.self::DS.'" Id="SigFrs"><ds:SignedInfo>'
            .$alg('CanonicalizationMethod', self::EXC).$alg('SignatureMethod', self::RSA_SHA256)
            .'<ds:Reference Id="r-id-frs" Type="" URI=""><ds:Transforms>'
            .$xpath('not(ancestor-or-self::ds:Signature)').$xpath('not(ancestor-or-self::RefTtnVal)').$alg('Transform', self::EXC)
            .'</ds:Transforms>'.$alg('DigestMethod', self::SHA256).'<ds:DigestValue>'.self::documentDigest($doc).'</ds:DigestValue></ds:Reference>'
            .'<ds:Reference Type="http://uri.etsi.org/01903#SignedProperties" URI="#xades-SigFrs"><ds:Transforms>'.$alg('Transform', self::EXC).'</ds:Transforms>'
            .$alg('DigestMethod', self::SHA256).'<ds:DigestValue/></ds:Reference></ds:SignedInfo>'
            .'<ds:SignatureValue Id="value-SigFrs"/><ds:KeyInfo><ds:X509Data>'.$certs.'</ds:X509Data></ds:KeyInfo>'
            .'<ds:Object><xades:QualifyingProperties xmlns:xades="'.self::XADES.'" Target="#SigFrs"><xades:SignedProperties Id="xades-SigFrs">'
            ."<xades:SignedSignatureProperties><xades:SigningTime>{$time}</xades:SigningTime>"
            .'<xades:SigningCertificateV2><xades:Cert><xades:CertDigest>'.$alg('DigestMethod', self::SHA256)
            .'<ds:DigestValue>'.base64_encode(hash('sha256', $der, true)).'</ds:DigestValue></xades:CertDigest>'
            .'<xades:IssuerSerialV2>'.self::issuerSerial($der).'</xades:IssuerSerialV2></xades:Cert></xades:SigningCertificateV2>'
            .'<xades:SignaturePolicyIdentifier><xades:SignaturePolicyId><xades:SigPolicyId><xades:Identifier Qualifier="OIDAsURN">'.self::POLICY_OID.'</xades:Identifier>'
            .'<xades:Description>Politique de Signature Electronique de Tunisie TradeNet</xades:Description></xades:SigPolicyId>'
            .'<xades:SigPolicyHash>'.$alg('DigestMethod', self::SHA256).'<ds:DigestValue>'.self::POLICY_HASH.'</ds:DigestValue></xades:SigPolicyHash>'
            .'<xades:SigPolicyQualifiers><xades:SigPolicyQualifier><xades:SPURI>'.self::POLICY_URL.'</xades:SPURI></xades:SigPolicyQualifier></xades:SigPolicyQualifiers>'
            .'</xades:SignaturePolicyId></xades:SignaturePolicyIdentifier>'
            .'<xades:SignerRoleV2><xades:ClaimedRoles><xades:ClaimedRole>Fournisseur</xades:ClaimedRole></xades:ClaimedRoles></xades:SignerRoleV2>'
            .'</xades:SignedSignatureProperties><xades:SignedDataObjectProperties><xades:DataObjectFormat ObjectReference="#r-id-frs">'
            .'<xades:MimeType>application/octet-stream</xades:MimeType></xades:DataObjectFormat></xades:SignedDataObjectProperties>'
            .'</xades:SignedProperties></xades:QualifyingProperties></ds:Object></ds:Signature>';

        $frag = $doc->createDocumentFragment();
        $frag->appendXML($sig);
        $doc->documentElement->appendChild($frag);

        // Reload so what gets signed is exactly what gets written out.
        $doc = self::load($doc->saveXML());
        $xp = self::xpath($doc);
        $props = $xp->query('//xades:SignedProperties')->item(0);
        $xp->query('//ds:Reference[@URI="#xades-SigFrs"]/ds:DigestValue')->item(0)->textContent = self::digest($props->C14N(true));
        $signature = '';
        if (! openssl_sign($xp->query('//ds:SignedInfo')->item(0)->C14N(true), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new InvalidTransition("The certificate's private key could not sign the invoice.");
        }
        $xp->query('//ds:SignatureValue')->item(0)->textContent = base64_encode($signature);

        return $doc->saveXML();
    }

    /**
     * Verify the supplier's signature (SigFrs) or TTN's (SigTTN): content and
     * properties untouched, signature made by the certificate it carries.
     * Whether that certificate is trusted and not revoked is not checked here.
     * Files re-indented after signing (TTN's own example is) are read without
     * their indentation, which is what was signed.
     *
     * @return array{errors: string[], signer: ?string}
     */
    public static function verify(string $xml, string $id = 'SigFrs'): array
    {
        $asIs = self::verifyDocument(self::load($xml), $id);

        return $asIs['errors'] === [] ? $asIs : self::verifyDocument(self::load($xml, false), $id);
    }

    private static function verifyDocument(DOMDocument $doc, string $id): array
    {
        $xp = self::xpath($doc);
        $sigs = $xp->query("/TEIF/ds:Signature[@Id='{$id}']");
        if ($sigs->length !== 1) {
            return ['errors' => [$id === 'SigFrs' ? 'The file must hold exactly one supplier signature (SigFrs).' : "The file does not carry TTN's signature (SigTTN)."], 'signer' => null];
        }
        /** @var DOMElement $sig */
        $sig = $sigs->item(0);
        $value = fn (string $q) => preg_replace('/\s+/', '', $xp->evaluate("string({$q})", $sig));

        $info = $xp->query('ds:SignedInfo', $sig)->item(0);
        $props = $xp->query(".//xades:SignedProperties[@Id='xades-{$id}']", $sig);
        if (! $info || $props->length !== 1 || $xp->evaluate('string(ds:SignedInfo/ds:SignatureMethod/@Algorithm)', $sig) !== self::RSA_SHA256) {
            return ['errors' => ["The signature does not follow TTN's format (XAdES-B, RSA-SHA256)."], 'signer' => null];
        }
        $errors = [];
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($value('(ds:KeyInfo//ds:X509Certificate)[1]'), 64, "\n")."-----END CERTIFICATE-----\n";
        $cert = @openssl_x509_parse($pem);
        if (! $cert || @openssl_verify($info->C14N(true), base64_decode($value('ds:SignatureValue')), $pem, OPENSSL_ALGO_SHA256) !== 1) {
            $errors[] = 'The signature does not match its certificate.';
        }
        if ($value("ds:SignedInfo/ds:Reference[@URI='#xades-{$id}']/ds:DigestValue") !== self::digest($props->item(0)->C14N(true))) {
            $errors[] = 'The signature properties were changed after signing.';
        }
        if ($value('ds:SignedInfo/ds:Reference[@URI=""]/ds:DigestValue') !== self::documentDigest($doc, $id === 'SigTTN')) {
            $errors[] = 'The invoice was changed after signing.';
        }

        return ['errors' => $errors, 'signer' => $cert ? self::name($cert) : null];
    }

    public static function name(array $cert): string
    {
        $cn = $cert['subject']['CN'] ?? '';

        return mb_substr(is_array($cn) ? implode(' ', $cn) : (string) $cn, 0, 200);
    }

    /** The invoice itself, without signatures, TTN's reference or indentation: equal strings mean equal invoices. */
    public static function fingerprint(string $xml): string
    {
        return self::documentDigest(self::load($xml, false));
    }

    /** Digest after exclusive C14N, without the signatures. The supplier signs before TTN adds its reference, so his digest leaves it out. */
    private static function documentDigest(DOMDocument $doc, bool $withReference = false): string
    {
        $copy = new DOMDocument;
        $copy->appendChild($copy->importNode($doc->documentElement, true));
        foreach (iterator_to_array(self::xpath($copy)->query('/TEIF/ds:Signature'.($withReference ? '' : ' | /TEIF/RefTtnVal'))) as $n) {
            $n->parentNode->removeChild($n);
        }

        return self::digest($copy->C14N(true));
    }

    private static function digest(string $data): string
    {
        return base64_encode(hash('sha256', $data, true));
    }

    public static function load(string $xml, bool $keepSpaces = true): DOMDocument
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = $keepSpaces;
        // No DOCTYPE: a TEIF file never has one, and it could smuggle entities in.
        if (stripos($xml, '<!DOCTYPE') !== false || ! @$doc->loadXML($xml, LIBXML_NONET)) {
            throw new InvalidTransition('The file is not valid XML.');
        }

        return $doc;
    }

    public static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('ds', self::DS);
        $xp->registerNamespace('xades', self::XADES);

        return $xp;
    }

    private static function der(string $pem): string
    {
        return base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    }

    // ---- IssuerSerialV2: DER of SEQUENCE { GeneralNames { [4] issuer }, serialNumber }

    public static function issuerSerial(string $der): string
    {
        $tbs = self::element($der, self::contentStart($der, 0));      // Certificate → TBSCertificate
        $pos = self::contentStart($tbs, 0);
        $next = function () use ($tbs, &$pos) {
            $raw = self::element($tbs, $pos);
            $pos += strlen($raw);

            return $raw;
        };
        $serial = $next();
        if (ord($serial[0]) === 0xA0) {                              // [0] version, optional
            $serial = $next();
        }
        $next();                                                      // signature algorithm
        $issuer = $next();

        return base64_encode(self::wrap(0x30, self::wrap(0x30, self::wrap(0xA4, $issuer)).$serial));
    }

    /** Offset where the content of the DER element at $at begins. */
    private static function contentStart(string $d, int $at): int
    {
        $len = ord($d[$at + 1]);

        return $at + 2 + ($len & 0x80 ? $len & 0x7F : 0);
    }

    /** The whole DER element (tag, length, content) at $at. */
    private static function element(string $d, int $at): string
    {
        $start = self::contentStart($d, $at);
        $len = ord($d[$at + 1]);
        if ($len & 0x80) {
            $len = 0;
            for ($i = $at + 2; $i < $start; $i++) {
                $len = ($len << 8) | ord($d[$i]);
            }
        }

        return substr($d, $at, $start - $at + $len);
    }

    private static function wrap(int $tag, string $content): string
    {
        $n = strlen($content);
        $bytes = ltrim(pack('N', $n), "\0");
        $len = $n < 0x80 ? chr($n) : chr(0x80 | strlen($bytes)).$bytes;

        return chr($tag).$len.$content;
    }
}
