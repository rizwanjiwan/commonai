<?php

/**
 * Manual Decisions API example. Run `php test/test-decisions.php` from the project root.
 * Uses OPEN_AI_KEY and OPEN_AI_MODEL from the existing config file and makes one paid API call.
 * The Decisions model is selected separately from the client's Responses model.
 */

use OpenAI\Responses\Decisions\ChoiceAnswer;
use OpenAI\Responses\Decisions\PredicateAnswer;
use OpenAI\Responses\Decisions\RefusalAnswer;
use OpenAI\Responses\Decisions\ScoreAnswer;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\commonai\openai\Client;
use rizwanjiwan\commonai\openai\DecisionChoice;
use rizwanjiwan\commonai\openai\DecisionQuestion;
use rizwanjiwan\commonai\openai\DecisionScoreLevel;

error_reporting(E_ALL);
date_default_timezone_set('America/Toronto');
require_once dirname(__DIR__) . '/vendor/autoload.php';

$log = LogManager::createLogger('TestDecisions');

try {
    $client = new Client(Config::get('OPEN_AI_KEY'), Config::get('OPEN_AI_MODEL'));
    $decision = $client->createDecision('gpt-6-luna')
        ->setInstructions('Evaluate the customer message using only the information provided.')
        ->setPrompt('I was charged twice for my order. Please refund the duplicate payment today.')
        ->addQuestion(DecisionQuestion::predicate('duplicate_charge', 'Does the customer report being charged twice?'))
        ->addQuestion(DecisionQuestion::choice('department', 'Choose the department that should handle this request.', array(
            new DecisionChoice('billing', 'Charges, refunds, and payments'),
            new DecisionChoice('technical', 'Product problems and troubleshooting')
        )))
        ->addQuestion(DecisionQuestion::score('urgency', 'Rate how urgently the customer wants a response.', array(
            new DecisionScoreLevel('low', 'No time pressure'),
            new DecisionScoreLevel('medium', 'A prompt response is requested'),
            new DecisionScoreLevel('high', 'Action is requested today')
        )))
        ->send();

    // Inspect the type before reading fields: any individual question may return a refusal.
    foreach ($decision->answers as $answer) {
        if ($answer instanceof RefusalAnswer) {
            echo $answer->name . ': the model declined to answer.' . PHP_EOL;
        } elseif ($answer instanceof PredicateAnswer) {
            echo $answer->name . ': probability ' . $answer->probability . PHP_EOL;
        } elseif ($answer instanceof ChoiceAnswer) {
            echo $answer->name . ': ' . json_encode($answer->choice) . ', confidence ' . $answer->confidence . PHP_EOL;
        } elseif ($answer instanceof ScoreAnswer) {
            echo $answer->name . ': score ' . $answer->score . ', confidence ' . $answer->confidence . PHP_EOL;
        }
    }

    // Named lookup avoids relying on answer positions. A refusal must still be handled.
    $department = $decision->getAnswer('department');
    if ($department instanceof ChoiceAnswer) {
        echo 'Route this request to: ' . $department->choice . PHP_EOL;
    }
    $log->info('Decisions example completed');
} catch (\Exception $e) {
    $log->error('Decisions example failed: ' . $e->getMessage());
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
