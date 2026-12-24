<?php

namespace Tests\Concerns;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

/**
 * Drives screens the way a browser does: only forms and controls that the page
 * really renders can be submitted, so a missing field fails the test.
 */
trait SubmitsRenderedForms
{
    /** @param array<string, mixed> $values */
    protected function submitForm(User $actor, string $page, string $actionPattern, array $values = []): TestResponse
    {
        $xpath = $this->renderedPage($actor, $page);
        $form = $this->findForm($xpath, $actionPattern);
        $this->assertNotNull($form, "Strona {$page} nie zawiera formularza {$actionPattern}.");

        $payload = [];
        $names = [];
        $controls = $xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form);
        $id = $form->getAttribute('id');
        $external = $id === '' ? [] : $xpath->query("//*[@name and @form='{$id}']");
        foreach ([...$controls, ...$external] as $control) {
            $name = $control->getAttribute('name');
            if ($control->hasAttribute('disabled') || $xpath->query('ancestor::fieldset[@disabled]', $control)->length > 0
                || ($control->hasAttribute('form') && $control->getAttribute('form') !== $id)) {
                continue;
            }
            $names[$name] = true;
            $value = array_key_exists($name, $values) ? $values[$name] : $this->defaultValue($control, $xpath);
            if ($control->hasAttribute('required')) {
                $this->assertNotContains($value, [null, '', []], "Pole wymagane {$name} w {$actionPattern} jest puste.");
            }
            if ($value !== null) {
                $payload[] = [$name, $value];
            }
        }
        foreach (array_keys($values) as $name) {
            $this->assertArrayHasKey($name, $names, "Formularz {$actionPattern} nie ma pola {$name}.");
        }

        $query = implode('&', array_merge(...array_map(
            fn (array $pair): array => array_map(
                fn ($value): string => rawurlencode($pair[0]).'='.rawurlencode((string) $value),
                (array) $pair[1],
            ),
            $payload,
        ) ?: [[]]));
        parse_str($query, $data);

        return $this->actingAs($actor)->from($page)->post($form->getAttribute('action'), $data);
    }

    protected function hasForm(User $actor, string $page, string $actionPattern): bool
    {
        return $this->findForm($this->renderedPage($actor, $page), $actionPattern) !== null;
    }

    protected function renderedPage(User $actor, string $page): DOMXPath
    {
        $html = $this->actingAs($actor)->get($page)->assertOk()->getContent();
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function findForm(DOMXPath $xpath, string $actionPattern): ?DOMElement
    {
        foreach ($xpath->query('//form') as $form) {
            if ($form instanceof DOMElement && preg_match($actionPattern, $form->getAttribute('action')) === 1) {
                return $form;
            }
        }

        return null;
    }

    private function defaultValue(DOMElement $control, DOMXPath $xpath): mixed
    {
        if ($control->tagName === 'textarea') {
            return $control->textContent;
        }
        if ($control->tagName === 'select') {
            $selected = [];
            foreach ($xpath->query('.//option[@selected]', $control) as $option) {
                $selected[] = $option->getAttribute('value');
            }
            if ($control->hasAttribute('multiple')) {
                return $selected ?: null;
            }

            return $selected[0] ?? $xpath->query('.//option', $control)->item(0)?->getAttribute('value');
        }
        if (in_array($control->getAttribute('type'), ['checkbox', 'radio'], true)) {
            return $control->hasAttribute('checked') ? ($control->getAttribute('value') ?: 'on') : null;
        }

        return $control->getAttribute('value');
    }
}
