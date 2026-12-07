<?php

namespace rizwanjiwan\commonai\openai;

use Monolog\Logger;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use rizwanjiwan\common\classes\LogManager;


class Client
{
    private ClientContract $client;

    private Logger $log;

    private string $model;

    public function __construct(string $apiKey, string $model)
    {
        $this->log = LogManager::createLogger('OpenAiClient');
        $this->log->debug('Creating OpenAI client with API key and model: ' . $model);
        $this->client = OpenAI::client($apiKey);
        $this->model = $model;
    }

    /**
     * Upload file to reference later
     * @param string $fileName the name and path to the file
     * @return File the uploaded file details
     */
    public function uploadFile(string $fileName): File
    {
        $this->log->debug('Uploading file '.$fileName.' to OpenAI');
        $response=$this->client->files()->upload([
            'file' => fopen($fileName, 'r'),
            'purpose' => 'user_data',
        ]);
        $file=new File($response);
        $this->log->debug('Uploaded file '.$file->id.' to OpenAI');
        return $file;
    }

    /**
     * @return File[]
     */
    public function listFiles():array
    {
        $this->log->debug('Listing files from OpenAI');
        $response=$this->client->files()->list();
        $files=[];
        foreach($response->data as $file)
        {
            $files[]=new File($file);
        }
        return $files;
    }

    /**
     * Check if a file exists
     * @param string $fileId
     * @return bool
     */
    public function fileExists(string $fileId):bool
    {
        $this->log->debug('Retrieve file '.$fileId.' from OpenAI');
        try{
            $this->client->files()->retrieve($fileId);
        }catch(\Exception $e){
            return false;
        }
        return true;
    }
    public function deleteFile(string $fileId):self
    {
        $this->log->debug('Deleting file '.$fileId.' from OpenAI');
        $this->client->files()->delete($fileId);
        return $this;
    }
    public function createUserMessage(?string $previousResponseId=null):UserMessage
    {
        return new UserMessage($this->client,$this->model,$previousResponseId);
    }

    /**
     * Create a text decision request using the same authenticated SDK client.
     * Select the Decisions model explicitly because it may differ from the Responses model.
     *
     * @param ?string $model The model supported by the Decisions API or null to use whatever client was set with.
     * @return DecisionRequest A new builder that can be sent once.
     * @throws ApiException If the model is blank.
     */
    public function createDecision(?string $model=null): DecisionRequest
    {
        return new DecisionRequest($this->client, $model??$this->model);
    }

}
