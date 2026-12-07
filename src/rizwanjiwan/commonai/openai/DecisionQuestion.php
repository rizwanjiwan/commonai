<?php

namespace rizwanjiwan\commonai\openai;

/**
 * Immutable text question created through a factory for its supported answer type.
 * Factories keep choices and score levels attached only to the matching question type.
 */
final class DecisionQuestion
{
    private const MIN_OPTIONS = 2;
    private const MAX_CHOICES = 255;
    private const MAX_SCORE_LEVELS = 10;

    public readonly string $name;
    public readonly string $type;
    public readonly string $instructions;
    /** @var list<DecisionChoice> Allowed categories for a choice question. */
    public readonly array $choices;
    /** @var list<DecisionScoreLevel> Rubric levels in increasing score order. */
    public readonly array $levels;

    /**
     * Store a question whose type-specific options have already been validated.
     *
     * @param string $name A nonempty identifier used to look up the answer.
     * @param string $type The API question type selected by a factory.
     * @param string $instructions Describes what to evaluate in the shared input.
     * @param list<DecisionChoice> $choices Validated categories, or an empty list.
     * @param list<DecisionScoreLevel> $levels Validated ordered levels, or an empty list.
     * @return void
     * @throws ApiException If the name is blank.
     */
    private function __construct(string $name, string $type, string $instructions, array $choices, array $levels)
    {
        if (trim($name) === '') {
            throw new ApiException('Decision question name must not be blank');
        }
        $this->name = $name;
        $this->type = $type;
        $this->instructions = $instructions;
        $this->choices = $choices;
        $this->levels = $levels;
    }

    /**
     * Ask for the probability that a condition is true.
     *
     * @param string $name The answer lookup name, unique within the request.
     * @param string $instructions The condition to evaluate.
     * @return self An immutable predicate question.
     * @throws ApiException If the name is blank.
     */
    public static function predicate(string $name, string $instructions): self
    {
        return new self($name, 'predicate', $instructions, array(), array());
    }

    /**
     * Ask the model to select one of two to 255 distinct typed categories.
     *
     * @param string $name The answer lookup name, unique within the request.
     * @param string $instructions Explains how to select the category.
     * @param list<DecisionChoice> $choices Allowed categories in the desired order.
     * @return self An immutable choice question.
     * @throws ApiException If the name, category count, types, or uniqueness are invalid.
     */
    public static function choice(string $name, string $instructions, array $choices): self
    {
        if (count($choices) < self::MIN_OPTIONS || count($choices) > self::MAX_CHOICES) {
            throw new ApiException('Decision choice question requires ' . self::MIN_OPTIONS . ' to ' . self::MAX_CHOICES . ' choices');
        }
        $values = array();
        foreach ($choices as $choice) {
            if (!$choice instanceof DecisionChoice) {
                throw new ApiException('Decision choices must be DecisionChoice objects');
            }
            // Strict comparison keeps a boolean distinct from a similarly named string.
            if (in_array($choice->value, $values, true)) {
                throw new ApiException('Decision choice values must be unique');
            }
            $values[] = $choice->value;
        }
        return new self($name, 'choice', $instructions, array_values($choices), array());
    }

    /**
     * Ask for a score against two to ten levels supplied in increasing order.
     *
     * @param string $name The answer lookup name, unique within the request.
     * @param string $instructions Explains how to apply the rubric.
     * @param list<DecisionScoreLevel> $levels Ordered rubric levels; the API assigns their indices.
     * @return self An immutable score question.
     * @throws ApiException If the name, level count, or level object types are invalid.
     */
    public static function score(string $name, string $instructions, array $levels): self
    {
        if (count($levels) < self::MIN_OPTIONS || count($levels) > self::MAX_SCORE_LEVELS) {
            throw new ApiException('Decision score question requires ' . self::MIN_OPTIONS . ' to ' . self::MAX_SCORE_LEVELS . ' levels');
        }
        foreach ($levels as $level) {
            if (!$level instanceof DecisionScoreLevel) {
                throw new ApiException('Decision levels must be DecisionScoreLevel objects');
            }
        }
        return new self($name, 'score', $instructions, array(), array_values($levels));
    }

    /**
     * Serialize only the fields supported by this question type.
     *
     * @return array<string, mixed> The question payload passed to the SDK.
     */
    public function toArray(): array
    {
        $question = array('type' => $this->type, 'name' => $this->name, 'instructions' => $this->instructions);
        if ($this->type === 'choice') {
            $question['choices'] = array();
            foreach ($this->choices as $choice) {
                $question['choices'][] = $choice->toArray();
            }
        } elseif ($this->type === 'score') {
            $question['levels'] = array();
            foreach ($this->levels as $level) {
                $question['levels'][] = $level->toArray();
            }
        }
        return $question;
    }
}
