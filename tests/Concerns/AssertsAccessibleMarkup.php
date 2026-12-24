<?php

namespace Tests\Concerns;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Rules that rendered screens must meet for keyboard and screen-reader users. */
trait AssertsAccessibleMarkup
{
    protected function assertAccessiblePage(string $html): void
    {
        [$document, $xpath] = $this->parseDocument($html);
        $this->assertDocumentBaseline($document, $xpath);
        $this->assertControlsHaveAccessibleNames($xpath);
        $this->assertLabelsReferenceControls($xpath);
        $this->assertSame(1, $xpath->query('//h1')->length, 'Ekran musi mieć jeden nagłówek pierwszego poziomu.');
        $unlabelled = $xpath->query('//main//label[not(@for) and not(.//input | .//select | .//textarea)]');
        $this->assertSame(0, $unlabelled->length, 'Etykieta bez kontrolki: '.trim((string) $unlabelled->item(0)?->textContent));
    }

    /** @return array{DOMDocument, DOMXPath} */
    protected function parseDocument(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return [$document, new DOMXPath($document)];
    }

    protected function assertDocumentBaseline(DOMDocument $document, DOMXPath $xpath): void
    {
        $this->assertSame('pl', $document->documentElement?->getAttribute('lang'));
        $this->assertNotSame('', trim((string) $xpath->evaluate('string(//title)')));
        $this->assertSame(1, $xpath->query('//main')->length, 'Dokument powinien mieć dokładnie jeden główny landmark.');
        $this->assertUniqueIds($xpath);

        foreach ($xpath->query('//a[@href]') as $link) {
            $this->assertInstanceOf(DOMElement::class, $link);
            $this->assertTrue($this->hasAccessibleName($link, $xpath), 'Link bez dostępnej nazwy: '.$link->getAttribute('href'));
        }
    }

    protected function assertControlsHaveAccessibleNames(DOMXPath $xpath): void
    {
        $controls = $xpath->query('//input[not(translate(@type, "HIDEN", "hiden")="hidden")] | //select | //textarea | //button | //summary');

        foreach ($controls as $control) {
            $this->assertInstanceOf(DOMElement::class, $control);
            $identity = $control->tagName.'#'.$control->getAttribute('id').'['.$control->getAttribute('name').']';
            $this->assertTrue($this->hasAccessibleName($control, $xpath), 'Kontrolka bez dostępnej nazwy: '.$identity);
        }
    }

    protected function hasAccessibleName(DOMElement $element, DOMXPath $xpath): bool
    {
        if (trim($element->getAttribute('aria-label')) !== '') {
            return true;
        }

        $labelledBy = preg_split('/\s+/', trim($element->getAttribute('aria-labelledby')), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($labelledBy ?: [] as $id) {
            if ($this->nodeTextById($xpath, $id) !== '') {
                return true;
            }
        }

        $id = $element->getAttribute('id');
        if ($id !== '') {
            foreach ($xpath->query('//label[@for]') as $label) {
                if ($label instanceof DOMElement && $label->getAttribute('for') === $id && trim($label->textContent) !== '') {
                    return true;
                }
            }
        }

        if ($xpath->query('ancestor::label[normalize-space(.) != ""]', $element)->length > 0) {
            return true;
        }

        if ($element->tagName === 'input' && trim($element->getAttribute('value')) !== '') {
            return in_array(strtolower($element->getAttribute('type')), ['button', 'submit', 'reset'], true);
        }

        return trim($element->textContent) !== '';
    }

    protected function nodeTextById(DOMXPath $xpath, string $id): string
    {
        foreach ($xpath->query('//*[@id]') as $candidate) {
            if ($candidate instanceof DOMElement && $candidate->getAttribute('id') === $id) {
                return trim($candidate->textContent);
            }
        }

        return '';
    }

    protected function assertUniqueIds(DOMXPath $xpath): void
    {
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $id = $node->getAttribute('id');
            $this->assertNotSame('', $id, 'Atrybut id nie może być pusty.');
            $this->assertArrayNotHasKey($id, $ids, 'Powtórzony identyfikator DOM: '.$id);
            $ids[$id] = true;
        }
    }

    protected function assertLabelsReferenceControls(DOMXPath $xpath): void
    {
        foreach ($xpath->query('//label[@for]') as $label) {
            $this->assertInstanceOf(DOMElement::class, $label);
            $targetId = $label->getAttribute('for');
            $target = null;
            foreach ($xpath->query('//*[@id]') as $candidate) {
                if ($candidate instanceof DOMElement && $candidate->getAttribute('id') === $targetId) {
                    $target = $candidate;
                    break;
                }
            }

            $this->assertInstanceOf(DOMElement::class, $target, 'Etykieta wskazuje nieistniejący identyfikator: '.$targetId);
            $this->assertContains($target->tagName, ['button', 'input', 'meter', 'output', 'progress', 'select', 'textarea'], 'Etykieta nie wskazuje kontrolki formularza: '.$targetId);
        }
    }
}
