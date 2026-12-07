<?php

namespace rizwanjiwan\commonai\openai;

use Monolog\Logger;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ServerException;
use OpenAI\Responses\Decisions\CreateResponse;
use rizwanjiwan\common\classes\LogManager;

/**
 * Builds a text-only Decisions request using the same fluent style as UserMessage.
 * The request evaluates all questions together and may be sent once.
 */
final class DecisionRequest
{
    private const MAX_QUESTIONS = 400;
    private const DEFAULT_RETRY_DELAY_SECONDS = 1;
    private const MAX_RETRY_DELAY_SECONDS = 2;

    private Logger $log;
    private ClientContract $client;
    private string $model;
    private ?string $prompt = null;
    private ?string $instructions = null;
    /** @var list<DecisionQuestion> Questions in the order they will be evaluated. */
    private array $questions = array();
    private bool $hasSent = false;

    /**
     * Prepare a builder using an authenticated SDK client and explicit Decisions model.
     *
     * @param ClientContract $client The SDK client shared with the library's Client.
     * @param string $model The model to use for this evaluation.
     * @return void
     * @throws ApiException If the model is blank.
     */
    public function __construct(ClientContract $client, string $model)
    {
        if (trim($model) === '') {
            throw new ApiException('Decision model must not be blank');
        }
        $this->client = $client;
        $this->model = $model;
        $this->log = LogManager::createLogger('DecisionRequest');
    }

    /**
     * Set the shared text evidence evaluated by every question.
     *
     * @param string $prompt The input text; an explicitly empty input is allowed.
     * @return self This builder for further configuration.
     */
    public function setPrompt(string $prompt): self
    {
        $this->prompt = $prompt;
        return $this;
    }

    /**
     * Set shared developer instructions ahead of the user evidence.
     *
     * @param string $instructions The guidance applied to every question.
     * @return self This builder for further configuration.
     */
    public function setInstructions(string $instructions): self
    {
        $this->instructions = $instructions;
        return $this;
    }

    /**
     * Append a uniquely named question while retaining evaluation order.
     *
     * @param DecisionQuestion $question The immutable question to evaluate.
     * @return self This builder for further configuration.
     * @throws ApiException If the name is already present or the question limit is reached.
     */
    public function addQuestion(DecisionQuestion $question): self
    {
        if (count($this->questions) >= self::MAX_QUESTIONS) {
            throw new ApiException('Decision requests support at most ' . self::MAX_QUESTIONS . ' questions');
        }
        foreach ($this->questions as $existingQuestion) {
            if ($existingQuestion->name === $question->name) {
                throw new ApiException('Duplicate decision question name: ' . $question->name);
            }
        }
        $this->questions[] = $question;
        return $this;
    }

    /**
     * Evaluate all questions once and return their typed answers.
     * Validation failures can be corrected before sending; an attempted API call consumes the builder.
     *
     * @return DecisionResponse The ordered results, including any per-question refusals.
     * @throws ApiException If already sent, incompletely configured, or the API request fails.
     */
    public function send(): DecisionResponse
    {
        if ($this->hasSent) {
            $this->log->error('Attempted to resend decision request');
            throw new ApiException('Decision request has already been sent');
        }
        if ($this->prompt === null || count($this->questions) === 0) {
            $this->log->error('Decision request requires a prompt and at least one question');
            throw new ApiException('You must provide a prompt and at least one decision question');
        }

        $payload = array('model' => $this->model, 'input' => $this->prompt, 'questions' => array());
        if ($this->instructions !== null) {
            $payload['input'] = array(
                array('role' => 'developer', 'content' => $this->instructions),
                array('role' => 'user', 'content' => $this->prompt)
            );
        }
        foreach ($this->questions as $question) {
            $payload['questions'][] = $question->toArray();
        }

        $this->hasSent = true;
        $this->log->debug('Sending decision request on model ' . $this->model . ' with ' . count($this->questions) . ' question(s)');
        try {
            $response = $this->createResponse($payload);
            $this->log->debug('Completed decision request on model ' . $this->model
                . ' (request ID ' . ($response->meta()->requestId ?? 'unavailable') . ')');
            return new DecisionResponse($response);
        } catch (\Exception $e) {
            $this->log->error('Decision request failed on model ' . $this->model . ': ' . $e->getMessage());
            throw new ApiException('Failed to send decision: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Retry a brief HTTP 503 once with the unchanged payload, matching UserMessage's policy.
     *
     * @param array<string, mixed> $payload The fully serialized SDK request.
     * @return CreateResponse The successful SDK response.
     * @throws \Exception If the SDK fails without an eligible retry or the second attempt fails.
     */
    private function createResponse(array $payload): CreateResponse
    {
        try {
            return $this->client->decisions()->create($payload);
        } catch (ServerException $e) {
            if ($e->response->getStatusCode() !== 503) {
                throw $e;
            }
            // Respect Retry-After in either supported format without extending the short wait limit.
            $retryAfter = trim($e->response->getHeaderLine('Retry-After'));
            $delay = self::DEFAULT_RETRY_DELAY_SECONDS;
            if (ctype_digit($retryAfter)) {
                $delay = (int)$retryAfter;
            } elseif ($retryAfter !== '') {
                $retryAt = strtotime($retryAfter);
                if ($retryAt !== false) {
                    $delay = max(0, $retryAt - time());
                }
            }
            $requestId = $e->response->getHeaderLine('x-request-id');
            $details = 'OpenAI returned HTTP 503 for decision on model ' . $this->model
                . ($requestId === '' ? '' : ' (request ID ' . $requestId . ')');
            if ($delay > self::MAX_RETRY_DELAY_SECONDS) {
                $this->log->warning($details . '. Retry-After exceeds the wait limit.');
                throw $e;
            }
            $this->log->warning($details . '. Retrying once after ' . $delay . ' second(s).');
            sleep($delay);
        }
        return $this->client->decisions()->create($payload);
    }
}
