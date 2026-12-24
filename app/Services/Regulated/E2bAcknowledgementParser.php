<?php

namespace App\Services\Regulated;

use DOMDocument;
use DOMXPath;
use Illuminate\Validation\ValidationException;

final class E2bAcknowledgementParser
{
    private const MAX_BYTES = 1_048_576;

    /** @return array{code:string,type_code:string,message_identifier:string,message:?string,errors:array<int,array{code:?string,text:string}>,raw_sha256:string} */
    public function parse(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['ack_xml' => 'ACK E2B jest pusty albo przekracza 1 MiB.']);
        }
        $upper = strtoupper($xml);
        if (str_contains($upper, '<!DOCTYPE') || str_contains($upper, '<!ENTITY')) {
            throw ValidationException::withMessages(['ack_xml' => 'ACK E2B nie może zawierać DTD ani encji.']);
        }

        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded || ! in_array($document->documentElement?->localName, ['MCCI_IN000002UV01', 'MCCI_IN200100UV01'], true)) {
            throw ValidationException::withMessages(['ack_xml' => 'Nieobsługiwany lub nieprawidłowy dokument ACK E2B.']);
        }

        $xpath = new DOMXPath($document);
        $ack = $xpath->query('//*[local-name()="acknowledgement"]')->item(0);
        $target = $xpath->query('//*[local-name()="targetMessage"]/*[local-name()="id"]')->item(0);
        $typeCode = strtoupper(trim((string) $ack?->attributes?->getNamedItem('typeCode')?->nodeValue));
        $messageIdentifier = trim((string) $target?->attributes?->getNamedItem('extension')?->nodeValue);
        if (! in_array($typeCode, ['AA', 'AE', 'AR'], true) || $messageIdentifier === '') {
            throw ValidationException::withMessages(['ack_xml' => 'ACK nie zawiera poprawnego typeCode lub identyfikatora wiadomości źródłowej.']);
        }

        $errors = [];
        foreach ($xpath->query('//*[local-name()="acknowledgementDetail"]') as $detail) {
            $code = $xpath->query('./*[local-name()="code"]', $detail)->item(0);
            $text = $xpath->query('./*[local-name()="text"]', $detail)->item(0);
            $errors[] = [
                'code' => $code?->attributes?->getNamedItem('code')?->nodeValue,
                'text' => trim((string) $text?->textContent),
            ];
        }
        $message = $errors !== []
            ? implode('; ', array_values(array_filter(array_column($errors, 'text'))))
            : null;

        return [
            'code' => $typeCode === 'AA' ? 'ACK' : 'NACK',
            'type_code' => $typeCode,
            'message_identifier' => $messageIdentifier,
            'message' => $message,
            'errors' => $errors,
            'raw_sha256' => hash('sha256', $xml),
        ];
    }
}
