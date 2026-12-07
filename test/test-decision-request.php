<?php

declare(strict_types=1);

/**
 * Offline Decisions regression checks. Run `php test/test-decision-request.php`.
 * SDK fakes and a mocked HTTP client verify payloads, answers, and retries without API credentials.
 */

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenAI\Contracts\ResponseContract;
use OpenAI\Contracts\ResponseStreamContract;
use OpenAI\Exceptions\ServerException;
use OpenAI\Responses\Decisions\ChoiceAnswer;
use OpenAI\Responses\Decisions\CreateResponse;
use OpenAI\Responses\Decisions\PredicateAnswer;
use OpenAI\Responses\Decisions\RefusalAnswer;
use OpenAI\Responses\Decisions\ScoreAnswer;
use OpenAI\Testing\ClientFake;
use OpenAI\Testing\Requests\TestRequest;
use OpenAI\Testing\Responses\Fixtures\Decisions\CreateResponseFixture;
use rizwanjiwan\commonai\openai\ApiException;
use rizwanjiwan\commonai\openai\Client;
use rizwanjiwan\commonai\openai\DecisionChoice;
use rizwanjiwan\commonai\openai\DecisionQuestion;
use rizwanjiwan\commonai\openai\DecisionRequest;
use rizwanjiwan\commonai\openai\DecisionScoreLevel;

require_once dirname(__DIR__) . '/vendor/autoload.php';

/** Records each attempted SDK call, including requests that fail before a retry. */
final class DecisionRecordingClientFake extends ClientFake
{
    /** @var list<array<string, mixed>> Serialized SDK request payloads in attempt order. */
    public array $requests = array();

    /**
     * Capture the request before delegating to the SDK's queued result or exception.
     *
     * @param TestRequest $request The SDK resource request to record.
     * @return ResponseContract|ResponseStreamContract|string The next queued SDK result.
     * @throws \Exception If the next queued result is an exception.
     */
    public function record(TestRequest $request): ResponseContract|ResponseStreamContract|string
    {
        $this->requests[] = $request->args()[0];
        return parent::record($request);
    }
}

/**
 * Fail the executable test when an expected condition is not met.
 *
 * @param bool $condition Whether the requirement holds.
 * @param string $message The failure explanation.
 * @return void
 * @throws RuntimeException If the condition is false.
 */
function requireDecisionCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Verify a failed send's attempt count, exception chain, and consumed state.
 *
 * @param list<\Exception> $failures Exceptions queued in API attempt order.
 * @return void
 * @throws RuntimeException If the request succeeds or failure handling is incorrect.
 */
function checkDecisionFailedSend(array $failures): void
{
    $client = new DecisionRecordingClientFake($failures);
    $request = (new DecisionRequest($client, 'test-decision-model'))
        ->setPrompt('Hello')->addQuestion(DecisionQuestion::predicate('greeting', 'Is this a greeting?'));
    try {
        $request->send();
        throw new RuntimeException('Expected the decision send to fail');
    } catch (ApiException $e) {
        requireDecisionCheck($e->getPrevious() === $failures[array_key_last($failures)], 'The SDK exception chain was lost');
        requireDecisionCheck(count($client->requests) === count($failures), 'Unexpected number of API attempts');
    }
    try {
        $request->send();
        throw new RuntimeException('A failed API attempt must consume the builder');
    } catch (ApiException $e) {
        requireDecisionCheck($e->getPrevious() === null, 'A second send should fail locally');
        requireDecisionCheck(count($client->requests) === count($failures), 'A second send reached the SDK');
    }
}

// Exercise the public factory without contacting OpenAI or reusing the Responses model.
$libraryClient = new Client('offline-key', 'responses-model');
requireDecisionCheck($libraryClient->createDecision('decisions-model') instanceof DecisionRequest, 'The public factory did not return a builder');
foreach (array('', '   ') as $model) {
    try {
        $libraryClient->createDecision($model);
        throw new RuntimeException('A blank Decisions model was accepted');
    } catch (ApiException $e) {
        requireDecisionCheck(str_contains($e->getMessage(), 'model'), 'Unexpected model validation error');
    }
}

$attributes = CreateResponseFixture::ATTRIBUTES;
// Use a boolean result to prove the SDK and wrapper retain the API's typed choice values.
$attributes['answers'][1]['choice'] = false;
$attributes['answers'][1]['probabilities'] = array(
    array('value' => false, 'probability' => 0.85),
    array('value' => 'false', 'probability' => 0.15)
);
$sdkResponse = CreateResponse::from($attributes, CreateResponse::fakeResponseMetaInformation());
$client = new DecisionRecordingClientFake(array($sdkResponse));
$request = (new DecisionRequest($client, 'test-decision-model'))
    ->setInstructions('Use only the supplied evidence.')
    ->setPrompt('A customer message')
    ->addQuestion(DecisionQuestion::predicate('is_spam', 'Is this spam?'))
    ->addQuestion(DecisionQuestion::choice('sentiment', 'Select a category.', array(
        new DecisionChoice(false, 'Boolean false'), new DecisionChoice('false')
    )))
    ->addQuestion(DecisionQuestion::score('urgency', 'Rate urgency.', array(
        new DecisionScoreLevel('low', 'No time pressure'),
        new DecisionScoreLevel('medium'), new DecisionScoreLevel('high')
    )))
    ->addQuestion(DecisionQuestion::predicate('unsafe_question', 'A question the model declines'));
$response = $request->send();
requireDecisionCheck(count($client->requests) === 1, 'Expected one evaluation request');
$payload = $client->requests[0];
requireDecisionCheck($payload === array(
    'model' => 'test-decision-model',
    'input' => array(
        array('role' => 'developer', 'content' => 'Use only the supplied evidence.'),
        array('role' => 'user', 'content' => 'A customer message')
    ),
    'questions' => array(
        array('type' => 'predicate', 'name' => 'is_spam', 'instructions' => 'Is this spam?'),
        array('type' => 'choice', 'name' => 'sentiment', 'instructions' => 'Select a category.', 'choices' => array(
            array('value' => false, 'description' => 'Boolean false'), array('value' => 'false')
        )),
        array('type' => 'score', 'name' => 'urgency', 'instructions' => 'Rate urgency.', 'levels' => array(
            array('label' => 'low', 'description' => 'No time pressure'), array('label' => 'medium'), array('label' => 'high')
        )),
        array('type' => 'predicate', 'name' => 'unsafe_question', 'instructions' => 'A question the model declines')
    )
), 'The Decisions payload did not match the API schema');

$predicate = $response->getAnswer('is_spam');
$choice = $response->getAnswer('sentiment');
$score = $response->getAnswer('urgency');
requireDecisionCheck($predicate instanceof PredicateAnswer && $predicate->probability === 0.97, 'Predicate probability was lost');
requireDecisionCheck($choice instanceof ChoiceAnswer && $choice->choice === false && $choice->confidence === 0.85, 'Typed choice or confidence was lost');
requireDecisionCheck($choice->probabilities[0]->value === false && $choice->probabilities[1]->value === 'false', 'Choice probability values were coerced');
requireDecisionCheck($score instanceof ScoreAnswer && $score->score === 2.5 && $score->confidence === 0.5, 'Score result was lost');
requireDecisionCheck($score->probabilities[1]->label === 'medium' && $score->probabilities[1]->probability === 0.5, 'Score distribution was lost');
requireDecisionCheck($response->getAnswer('unsafe_question') instanceof RefusalAnswer, 'Refusal was not preserved');
requireDecisionCheck($response->answers === $sdkResponse->answers, 'Answer order or object identity changed');
try {
    $response->getAnswer('missing');
    throw new RuntimeException('Unknown answer lookup must fail');
} catch (ApiException $e) {
    requireDecisionCheck(str_contains($e->getMessage(), 'missing'), 'Missing answer error did not identify the name');
}
try {
    $request->send();
    throw new RuntimeException('A successful builder was sent twice');
} catch (ApiException $e) {
    requireDecisionCheck(count($client->requests) === 1, 'Duplicate send reached the SDK');
}
echo 'Decision payload and typed answer checks passed.' . PHP_EOL;

// Exercise the real SDK resource and JSON parsing while keeping HTTP entirely offline.
$http = new MockHandler(array(new Response(200, array('x-request-id' => 'offline-decision'), json_encode($attributes, JSON_THROW_ON_ERROR))));
$sdk = OpenAI::factory()->withApiKey('offline-key')
    ->withHttpClient(new HttpClient(array('handler' => HandlerStack::create($http))))->make();
$wireResponse = (new DecisionRequest($sdk, 'wire-model'))->setPrompt('Wire evidence')
    ->setInstructions('Wire instructions')
    ->addQuestion(DecisionQuestion::predicate('is_spam', 'Is this spam?'))->send();
$wireRequest = $http->getLastRequest();
requireDecisionCheck($wireRequest !== null && $wireRequest->getMethod() === 'POST', 'SDK did not send an HTTP POST');
requireDecisionCheck((string)$wireRequest->getUri() === 'https://api.openai.com/v1/decisions', 'SDK used the wrong endpoint');
$wirePayload = json_decode((string)$wireRequest->getBody(), true, flags: JSON_THROW_ON_ERROR);
requireDecisionCheck($wirePayload === array(
    'model' => 'wire-model',
    'input' => array(
        array('role' => 'developer', 'content' => 'Wire instructions'),
        array('role' => 'user', 'content' => 'Wire evidence')
    ),
    'questions' => array(array('type' => 'predicate', 'name' => 'is_spam', 'instructions' => 'Is this spam?'))
), 'SDK changed the serialized request');
requireDecisionCheck($wireResponse->getAnswer('sentiment') instanceof ChoiceAnswer, 'SDK did not parse a typed choice');
requireDecisionCheck($wireResponse->getAnswer('unsafe_question') instanceof RefusalAnswer, 'SDK did not parse a refusal');
echo 'Decision SDK HTTP serialization checks passed.' . PHP_EOL;

// Incomplete requests remain editable because no API attempt has been made.
$client = new DecisionRecordingClientFake(array($sdkResponse));
$request = new DecisionRequest($client, 'test-model');
try {
    $request->send();
    throw new RuntimeException('An unconfigured request was sent');
} catch (ApiException $e) {
    requireDecisionCheck(count($client->requests) === 0, 'Unconfigured request reached the SDK');
}
$request->setPrompt('');
try {
    $request->send();
    throw new RuntimeException('A request without questions was sent');
} catch (ApiException $e) {
    requireDecisionCheck(count($client->requests) === 0, 'Questionless request reached the SDK');
}
$request->addQuestion(DecisionQuestion::predicate('check', 'Evaluate empty input.'))->send();
requireDecisionCheck($client->requests[0]['input'] === '', 'Explicit empty text was not accepted');

$request = (new DecisionRequest(new DecisionRecordingClientFake(array()), 'test-model'))
    ->addQuestion(DecisionQuestion::predicate('duplicate', 'First'));
try {
    $request->send();
    throw new RuntimeException('A request without a prompt was sent');
} catch (ApiException $e) {
    requireDecisionCheck(str_contains($e->getMessage(), 'prompt'), 'Unexpected missing prompt error');
}
try {
    $request->addQuestion(DecisionQuestion::predicate('duplicate', 'Second'));
    throw new RuntimeException('Duplicate question name was accepted');
} catch (ApiException $e) {
    requireDecisionCheck(str_contains($e->getMessage(), 'duplicate'), 'Unexpected duplicate question error');
}
foreach (array('', '   ') as $name) {
    try {
        DecisionQuestion::predicate($name, 'Test');
        throw new RuntimeException('Blank question name was accepted');
    } catch (ApiException $e) {
        requireDecisionCheck(str_contains($e->getMessage(), 'name'), 'Unexpected question name error');
    }
}

// Boundary counts verify both API limits and acceptance at the maximum.
foreach (array(0, 1, 2, 255, 256) as $count) {
    $choices = array();
    for ($index = 0; $index < $count; $index++) {
        $choices[] = new DecisionChoice('choice-' . $index);
    }
    $accepted = true;
    try {
        DecisionQuestion::choice('category', 'Select.', $choices);
    } catch (ApiException $e) {
        $accepted = false;
    }
    requireDecisionCheck($accepted === ($count >= 2 && $count <= 255), 'Incorrect choice count limit: ' . $count);
}
foreach (array(0, 1, 2, 10, 11) as $count) {
    $levels = array();
    for ($index = 0; $index < $count; $index++) {
        $levels[] = new DecisionScoreLevel('level-' . $index);
    }
    $accepted = true;
    try {
        DecisionQuestion::score('rating', 'Rate.', $levels);
    } catch (ApiException $e) {
        $accepted = false;
    }
    requireDecisionCheck($accepted === ($count >= 2 && $count <= 10), 'Incorrect score level limit: ' . $count);
}
foreach (array(
    array(new DecisionChoice('same'), new DecisionChoice('same')),
    array(new DecisionChoice(false), new DecisionChoice(false)),
    array(new DecisionChoice('valid'), 'invalid')
) as $choices) {
    try {
        DecisionQuestion::choice('invalid', 'Select.', $choices);
        throw new RuntimeException('Invalid choice definitions were accepted');
    } catch (ApiException $e) {
        requireDecisionCheck(str_contains($e->getMessage(), 'choice'), 'Unexpected choice validation error');
    }
}
try {
    DecisionQuestion::score('invalid', 'Rate.', array(new DecisionScoreLevel('valid'), 'invalid'));
    throw new RuntimeException('Invalid score level type was accepted');
} catch (ApiException $e) {
    requireDecisionCheck(str_contains($e->getMessage(), 'level'), 'Unexpected score level validation error');
}
$request = new DecisionRequest(new DecisionRecordingClientFake(array()), 'test-model');
for ($index = 0; $index < 400; $index++) {
    $request->addQuestion(DecisionQuestion::predicate('question-' . $index, 'Test'));
}
try {
    $request->addQuestion(DecisionQuestion::predicate('overflow', 'Test'));
    throw new RuntimeException('Question limit was not enforced');
} catch (ApiException $e) {
    requireDecisionCheck(str_contains($e->getMessage(), '400'), 'Unexpected question limit error');
}
echo 'Decision validation checks passed.' . PHP_EOL;

$temporaryFailure = new ServerException(new Response(503, array('Retry-After' => '0', 'x-request-id' => 'decision-retry')));
$client = new DecisionRecordingClientFake(array($temporaryFailure, $sdkResponse));
$response = (new DecisionRequest($client, 'test-model'))->setPrompt('Test')
    ->addQuestion(DecisionQuestion::predicate('is_spam', 'Is this spam?'))->send();
requireDecisionCheck($response->getAnswer('is_spam') instanceof PredicateAnswer, 'Retry did not return answers');
requireDecisionCheck(count($client->requests) === 2 && $client->requests[0] === $client->requests[1], 'Retry changed the payload or attempt count');
// Missing and expired Retry-After values exercise the default and HTTP-date retry paths.
foreach (array(
    new ServerException(new Response(503)),
    new ServerException(new Response(503, array('Retry-After' => gmdate('D, d M Y H:i:s', time() - 60) . ' GMT')))
) as $failure) {
    $client = new DecisionRecordingClientFake(array($failure, $sdkResponse));
    (new DecisionRequest($client, 'test-model'))->setPrompt('Test')
        ->addQuestion(DecisionQuestion::predicate('is_spam', 'Is this spam?'))->send();
    requireDecisionCheck(count($client->requests) === 2 && $client->requests[0] === $client->requests[1], 'Default or HTTP-date retry failed');
}
checkDecisionFailedSend(array($temporaryFailure, new ServerException(new Response(503))));
checkDecisionFailedSend(array(new ServerException(new Response(503, array('Retry-After' => '60')))));
checkDecisionFailedSend(array(new ServerException(new Response(503, array('Retry-After' => gmdate('D, d M Y H:i:s', time() + 60) . ' GMT')))));
checkDecisionFailedSend(array(new ServerException(new Response(500))));
checkDecisionFailedSend(array(new RuntimeException('Simulated transport failure')));
echo 'Decision retry and error checks passed.' . PHP_EOL;
