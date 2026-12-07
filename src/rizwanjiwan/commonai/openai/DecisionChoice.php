<?php

namespace rizwanjiwan\commonai\openai;

/**
 * An allowed category and its optional explanation for a choice question.
 * Boolean values remain distinct from strings such as "true" and "false".
 */
final class DecisionChoice
{
    public readonly string|bool $value;
    public readonly ?string $description;

    /**
     * Define a category the model can select.
     *
     * @param string|bool $value The exact value returned when this category is selected.
     * @param string|null $description Explains when this category applies, or null to omit it.
     * @return void
     */
    public function __construct(string|bool $value, ?string $description = null)
    {
        $this->value = $value;
        $this->description = $description;
    }

    /**
     * Serialize the category at the SDK request boundary.
     *
     * @return array{value: string|bool, description?: string} The API choice definition.
     */
    public function toArray(): array
    {
        $choice = array('value' => $this->value);
        if ($this->description !== null) {
            $choice['description'] = $this->description;
        }
        return $choice;
    }
}
