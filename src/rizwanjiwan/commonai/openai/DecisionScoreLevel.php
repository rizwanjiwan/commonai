<?php

namespace rizwanjiwan\commonai\openai;

/**
 * A named level in an ordered scoring rubric. Its position determines its score index.
 */
final class DecisionScoreLevel
{
    public readonly string $label;
    public readonly ?string $description;

    /**
     * Define a level from the scoring rubric.
     *
     * @param string $label A readable name for the level.
     * @param string|null $description Explains when this level applies, or null to omit it.
     * @return void
     */
    public function __construct(string $label, ?string $description = null)
    {
        $this->label = $label;
        $this->description = $description;
    }

    /**
     * Serialize the level at the SDK request boundary.
     *
     * @return array{label: string, description?: string} The API level definition.
     */
    public function toArray(): array
    {
        $level = array('label' => $this->label);
        if ($this->description !== null) {
            $level['description'] = $this->description;
        }
        return $level;
    }
}
