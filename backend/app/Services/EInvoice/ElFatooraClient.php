<?php

namespace App\Services\EInvoice;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * TTN's El Fatoora web service ("Spécifications techniques Web Services" v4.0):
 * saveEfact deposits a signed invoice, consultEfact looks one up.
 *
 * The service only answers TTN subscribers. The published document names the
 * parameters but not how they are spelled in the message, so that is the
 * ELFATOORA_PARAM_STYLE setting: "named" (login, password…) or "arg" (arg0,
 * arg1…, the JAX-WS default).
 */
class ElFatooraClient
{
    private const NS = 'http://services.elfatoura.tradenet.com.tn/';

    public static function configured(): bool
    {
        $c = config('services.elfatoora');

        return str_starts_with((string) $c['url'], 'https://') && filled($c['login']) && filled($c['password']);
    }

    /** Deposit a signed invoice. @return array{message: string, id: ?string, refused: bool} */
    public static function save(string $signedXml): array
    {
        $message = trim(self::call('saveEfact', ['documentEfact' => base64_encode($signedXml)])->textContent);
        // TTN answers success and failure alike with a free text.
        $refused = $message === '' || (bool) preg_match('/err(eu|o)r|échec|echec|échou|echou|invalid|incorrect|refus|rejet|non autoris/iu', $message);

        return ['message' => $message, 'refused' => $refused, 'id' => ! $refused && preg_match('/\d{2,}/', $message, $m) ? $m[0] : null];
    }

    /** Look a document up. @return ?array{reference: string, xml: ?string, errors: string[]} null when TTN has no trace of it */
    public static function consult(string $number, ?string $id): ?array
    {
        $criteria = $id ? ['idSaveEfact' => $id] : ['documentNumber' => $number];
        $response = self::call('consultEfact', ['efactCriteria' => $criteria]);
        $child = function (DOMElement $e, string $name): string {
            foreach ($e->childNodes as $c) {
                if ($c instanceof DOMElement && $c->localName === $name) {
                    return trim($c->textContent);
                }
            }

            return '';
        };
        foreach ($response->childNodes as $row) {
            if (! $row instanceof DOMElement) {
                continue;
            }
            $found = $child($row, 'documentNumber');
            if ($found !== '' && $found !== $number) {
                continue;
            }
            $errors = [];
            foreach ($row->childNodes as $c) {
                if ($c instanceof DOMElement && $c->localName === 'listAcknowlegments') {
                    $errors[] = trim(preg_replace('/\s+/', ' ', implode(' ', array_map(fn ($n) => $n->textContent, iterator_to_array($c->childNodes)))));
                }
            }

            return ['reference' => $child($row, 'generatedRef'), 'xml' => base64_decode($child($row, 'xmlContent')) ?: null,
                'errors' => array_values(array_filter($errors))];
        }

        return null;
    }

    private static function call(string $operation, array $params): DOMElement
    {
        if (! self::configured()) {
            throw new InvalidTransition('The El Fatoora connection is not configured.');
        }
        $c = config('services.elfatoora');
        $params = ['login' => $c['login'], 'password' => $c['password'],
            'matricule' => $c['matricule'] ?: TeifBuilder::normaliseId(CompanyProfile::current()->fullTaxId())] + $params;

        $doc = new DOMDocument('1.0', 'UTF-8');
        $soap = 'http://schemas.xmlsoap.org/soap/envelope/';
        $env = $doc->appendChild($doc->createElementNS($soap, 'soapenv:Envelope'));
        $op = $env->appendChild($doc->createElementNS($soap, 'soapenv:Body'))->appendChild($doc->createElementNS(self::NS, "ser:{$operation}"));
        $i = 0;
        foreach ($params as $name => $value) {
            $e = $op->appendChild($doc->createElement($c['param_style'] === 'arg' ? "arg{$i}" : $name));
            $i++;
            foreach (is_array($value) ? $value : [] as $k => $v) {
                $e->appendChild($doc->createElement($k))->appendChild($doc->createTextNode((string) $v));
            }
            if (! is_array($value)) {
                $e->appendChild($doc->createTextNode((string) $value));
            }
        }

        try {
            $response = Http::timeout(60)->connectTimeout(10)->withHeaders(['SOAPAction' => '""'])
                ->withBody($doc->saveXML(), 'text/xml; charset=utf-8')->post($c['url']);
        } catch (ConnectionException $e) {
            // Never reached TTN, as opposed to sent with no answer.
            $never = (bool) preg_match('/cURL error (6|7|35|60)\b|connection timed out|failed to connect/i', $e->getMessage());
            throw $never ? new InvalidTransition('El Fatoora could not be reached. Nothing was sent.') : new NoAnswer('El Fatoora did not answer in time.');
        }

        $body = new DOMDocument;
        if (stripos($response->body(), '<!DOCTYPE') !== false || ! @$body->loadXML($response->body(), LIBXML_NONET)) {
            throw new NoAnswer("El Fatoora gave an unreadable answer (HTTP {$response->status()}).");
        }
        $xp = new DOMXPath($body);
        if ($fault = trim($xp->evaluate('string(//*[local-name()="Fault"]/faultstring)'))) {
            throw new InvalidTransition("El Fatoora refused the request: {$fault}");
        }
        $result = $xp->query("//*[local-name()='{$operation}Response']")->item(0);
        if (! $result) {
            throw new NoAnswer("El Fatoora gave an unreadable answer (HTTP {$response->status()}).");
        }

        return $result;
    }
}
