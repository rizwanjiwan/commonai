<?php

namespace rizwanjiwan\commonai\openai;

use OpenAI\Responses\Decisions\ChoiceAnswer;
use OpenAI\Responses\Decisions\CreateResponse;
use OpenAI\Responses\Decisions\PredicateAnswer;
use OpenAI\Responses\Decisions\RefusalAnswer;
use OpenAI\Responses\Decisions\ScoreAnswer;

/**
 * Ordered Decisions results using the SDK's immutable typed answers.
 * Refusals are preserved per question and do not discard successful answers.
 */
final class DecisionResponse
{
    /** @var list<PredicateAnswer|ChoiceAnswer|ScoreAnswer|RefusalAnswer> Answers in question order. */
    public readonly array $answers;

    /**
     * Retain the SDK's typed results without inventing Responses API metadata.
     *
     * @param CreateResponse $response The successful Decisions SDK response.
     * @return void
     */
    public function __construct(CreateResponse $response)
    {
        $this->answers = array_values($response->answers);
    }

    /**
     * Look up a named answer, including a refusal when the model declined that question.
     * Callers should inspect the answer class before reading type-specific fields.
     *
     * @param string $name The exact name supplied when defining the question.
     * @return PredicateAnswer|ChoiceAnswer|ScoreAnswer|RefusalAnswer The named typed answer.
     * @throws ApiException If the response contains no answer with this name.
     */
    public function getAnswer(string $name): PredicateAnswer|ChoiceAnswer|ScoreAnswer|RefusalAnswer
    {
        foreach ($this->answers as $answer) {
            if ($answer->name === $name) {
                return $answer;
            }
        }
        throw new ApiException('Decision answer not found: ' . $name);
    }
}
