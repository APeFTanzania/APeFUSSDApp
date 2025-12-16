<?php

namespace App\Http\Controllers;

use App\Jobs\CreateNewAccount;
use App\Models\Investor;
use App\Models\Prompt;
use App\Models\PromptResponse;
use App\Models\ussdSession;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class USSDController extends Controller
{
    private $currentSession = [];
    public function handleUSSD(Request $request)
    {

        // Log the incoming request for debugging
        Log::info('USSD Request Received:', $request->all());

        // Validate required parameters
        $validator = Validator::make($request->all(), [
            'INPUT' => 'required',
            'MSISDN' => 'required',
            'FSESSION' => 'required',
            'NEW_REQUEST' => 'required|in:0,1',
            'SHORT_CODE' => 'required',
            'LOGIN' => 'required',
            'PASSWORD' => 'required'
        ]);


        if ($validator->fails()) {
            Log::warning('USSD Request Validation:', $validator->errors()->toArray());
            return $this->buildResponse('Invalid request parameters', 'FB');
        }

        // Authenticate request
        if (!$this->authenticate($request->LOGIN, $request->PASSWORD)) {
            Log::warning('USSD Authentication Failed for MSISDN: ' . $request->MSISDN);
            return $this->buildResponse('Authentication failed', 'FB');
        }

        $input = $request->INPUT;
        $msisdn = $request->MSISDN;
        $sessionId = $request->FSESSION;
        $isNewRequest = $request->NEW_REQUEST == 1;
        // $this->clearSession($sessionId);

        // Process USSD input
        $response = $this->processUSSDInput($input, $msisdn, $sessionId, $isNewRequest);

        return $response;
    }

    /**
     * Process USSD input and determine response
     */
    private function processUSSDInput($input, $msisdn, $sessionId, $isNewRequest)
    {
        Log::info("Processing USSD Input: ", [
            'input' => $input,
            'msisdn' => $msisdn,
            'sessionId' => $sessionId,
            'isNewRequest' => $isNewRequest
        ]);
        // If it's a new request, show main menu
        if ($isNewRequest) {
            $this->initializeSession($sessionId, $msisdn);
        }

        $sessionData = $this->getSessionData($sessionId);
        Log::info("Current Session Data: " . json_encode($sessionData));
        $lastPromptId = ussdSession::where('session_id', $sessionId)
            ->where('text_from', 'apef')
            ->where('text_to', $msisdn)
            ->orderBy('id', 'desc')
            ->first();

        if ($lastPromptId == null) {
            $lastPromptId = null;
        } else {
            $lastPromptId = $lastPromptId->input;
        }

        Log::info("Last Prompt ID Retrieved: $lastPromptId");
        $response = $this->findPromptResponse($input, $lastPromptId, $sessionData);
        Log::info("Response Determined: " . json_encode($response));

        return $this->buildResponse($response);
    }

    /**
     * Find prompt response based on input and last prompt
     */
    private function findPromptResponse($input, $lastPromptId, $sessionData)
    {
        Log::info("Finding Prompt Response for Input: $input, Last Prompt ID: $lastPromptId");
        // Look for predefined response in database

        // initiateRegistration
        $integer = array(
            1,
            2,
            3,
            4,
            5,
            6,
            7,
            8,
            9,
            0,
            00,
            "*150*74#"
        );

        if (in_array($input, $integer)) {
            $promptResponse = PromptResponse::where('input', $input)
                ->where('last_prompt_id', $lastPromptId)
                ->first();
                
            if (!empty($promptResponse->method)) {
                return $this->executeMethod($promptResponse->method, $sessionData, $input, $promptResponse);
            }

            if ($promptResponse) {
                Log::info("Prompt Response Found: ", $promptResponse->toArray());
                // Get the response prompt
                $prompt = Prompt::find($promptResponse->respons_prompt_id);
                if ($prompt && $prompt->status === 'Active') {
                    // if in local environment, log the prompt text
                    $session = new ussdSession();
                    $session->session_id = $sessionData['session_id'];
                    $session->text_from = 'apef';
                    $session->text_to = $sessionData['msisdn'];
                    $session->input = $prompt->id;
                    $session->message_type = 'text';
                    $session->created_at = now();
                    $session->save();

                    if (app()->environment('local')) {
                        return $prompt->prompt_text;
                    } else {
                        return [
                            'message' => $prompt->prompt_text,
                            'freeflow' => 'FC',
                            'session_data' => [
                                'last_prompt_id' => $prompt->id
                            ]
                        ];
                    }
                } else {
                    return $this->handleUnknownInput($sessionData);
                }
            }
            Log::info("No Prompt Response Found for Input: $input, Last Prompt ID: $lastPromptId");
            return $this->handleUnknownInput($sessionData);
        } else {
            Log::info("Input is string");

            $promptResponse = PromptResponse::where('input', null)
                ->where('last_prompt_id', $lastPromptId)
                ->first();

            if (!empty($promptResponse->method)) {
                return $this->executeMethod($promptResponse->method, $sessionData, $input, $promptResponse);
            }else{
                //log no response found
                Log::info("No Prompt Response Found for String Input: $input, Last Prompt ID: $lastPromptId");
                return $this->handleUnknownInput($sessionData);
            }
        }
    }

    /**
     * Execute custom method
     */
    private function executeMethod($methodName, $sessionData, $input, $promptResponse)
    {
        // Implement custom methods based on your business logic
        switch ($methodName) {
            case 'view_balance':
                return $this->viewBalance($sessionData, $input, $promptResponse);
            case 'new_investor_menu':
                return $this->handleNewInvestorRegistration($input, $sessionData, $promptResponse);
            case 'process_top_up':
                return $this->processTopUp($sessionData, $input, $promptResponse);
            case 'processRedemption':
                // return $this->processRedemption($sessionData);
            case 'sendStatement':
                // return $this->sendStatement($sessionData);
            case 'changePin':
                return $this->handleChangePin($input, $sessionData, $promptResponse);
            case 'complete_registration':
                // log promptResponse
                $sessionData['data']['fund_id'] = $input;
                $this->updateSession($sessionData['session_id'], $sessionData);
                Log::info("stored Data in Fund Id " . $input);
                Log::info("Final Session Data for Account Creation " . json_encode($sessionData));
                
                $dobParts = explode('/', $sessionData['data']['investor_dob']);
                $formattedDob = $dobParts[2] . '-' . $dobParts[1] . '-' . $dobParts[0];
                $sessionData['data']['investor_dob'] = $formattedDob;

                // Expload full name into first, middle, last
                $names = explode(' ', $sessionData['data']['full_name']);
                $firstName = $names[0];
                $lastName = $names[1];
                $middleName = $names[2];
                $accountCreationData = [];
                $accountCreationData["firstName"]       =  $firstName;
                $accountCreationData["middleName"]      =  $middleName;
                $accountCreationData["lastName"]        =  $lastName;
                $accountCreationData["phoneNumber"]     =  $sessionData['msisdn'];
                $accountCreationData["idType"]          =  "NIDA";
                $accountCreationData["idNumber"]        =  $sessionData['data']['national_id'];
                $accountCreationData["dob"]             =  $sessionData['data']['investor_dob'];

                // Send data to account creation service - run in backgorund do not wait for response
                // $this->sendToJGD($endpoint = 'createAccount', $accountCreationData);
                try {
                    Log::info("Dispatching CreateNewAccount Job with Data: " . json_encode($accountCreationData));
                    CreateNewAccount::dispatch($accountCreationData);
                } catch (\Exception $e) {
                    Log::error("Failed to dispatch CreateNewAccount Job: " . $e->getMessage());
                }
                

                // Log::info("Response Determined: ". json_encode($response) );

                Log::info("Complete Registraion " . json_encode($accountCreationData));
                $this->clearSession($sessionData['session_id']);
                return $this->buildResponse(Prompt::find($promptResponse->respons_prompt_id)->prompt_text, 'FC');
            default:
                return $this->handleUnknownInput($sessionData);
        }
    }

    /**
     * Handle PIN change flow
     */
    private function handleChangePin($input, $sessionData, $promptResponse){
        Log::info("Current Session Data " . json_encode($sessionData));

        // Initialize workflow
        if (empty($sessionData['data'])) {
            $step = 'enter_old_pin';
            $pinData = [];
        } else {
            $pinData = $sessionData;
            $step = $sessionData['step'];
        }

        Log::info("Current PIN Data " . json_encode($pinData));

        switch ($step) {

            /**
             * STEP 1: Enter Old PIN
             */
            case 'enter_old_pin':

                // get old pin or otp if old pin is empty in the investor table
                $investor = Investor::where('phone', $sessionData['msisdn'])->first();
                if (empty($investor->pin)) {
                    $investorOldPin = $investor->otp;
                } else {
                    $investorOldPin = $investor->pin;
                }

                if ($investorOldPin != $input ) {
                    # code...
                    $message = "PIN ya zamani si sahihi. Tafadhali jaribu tena.";
                    return $this->buildResponse($message);
                }

                // Store old PIN
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $pinData['data']['old_pin'] = $input;
                $pinData['step'] = 'enter_new_pin';

                $this->updateSession($sessionData['session_id'], $pinData);

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($response->prompt_text);


            /**
             * STEP 2: Enter New PIN
             */
            case 'enter_new_pin':

                if (!is_numeric($input) || strlen($input) !== 4) {
                    $message = "PIN mpya lazima iwe tarakimu 4.";
                    return $this->buildResponse($message);
                }

                $investor = Investor::where('phone', $sessionData['msisdn'])->first();
                if (empty($investor->pin)) {
                    $investorOldPin = $investor->otp;
                } else {
                    $investorOldPin = $investor->pin;
                }
                // Check new PIN is not same as old PIN
                if ($input === $investorOldPin) {
                    $message = "PIN mpya haiwezi kufanana na ya zamani. Tafadhali ingiza PIN mpya.";
                    return $this->buildResponse($message);
                }

                $investor->pin = $input;
                $investor->otp = null; // clear otp after pin change
                $investor->save();

                $response = Prompt::find($promptResponse->respons_prompt_id);
                $pinData['data']['new_pin'] = $input;
                $pinData['step'] = 'confirm_new_pin';

                $this->updateSession($sessionData['session_id'], $pinData);

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($response->prompt_text);


            /**
             * STEP 3: Confirm New PIN
             */
            case 'confirm_new_pin':

                if (!is_numeric($input) || strlen($input) !== 4) {
                    $message = "PIN lazima iwe tarakimu 4.";
                    return $this->buildResponse($message);
                }

                // Check match
                if ($input !== $pinData['data']['new_pin']) {
                    $message = "PIN hazifanani. Jaribu tena.";
                    // Reset to new PIN step
                    $pinData['step'] = 'enter_new_pin';
                    $this->updateSession($sessionData['session_id'], $pinData);
                    return $this->buildResponse($message);
                }

                // Final success message
                $response = Prompt::find($promptResponse->respons_prompt_id);

                // --- CALL YOUR BACKEND SERVICE HERE ---
                // e.g. $this->updatePinInCore($pinData['data'], $sessionData['msisdn']);

                $this->clearSession($sessionData['session_id']);


                $smsClient = new Client([
                    'headers' => [
                        'Api-Key'       => 'dfcc714a-ce73-4a53-ab92-e34117d77dcb',
                        'Content-Type'  => 'application/json',
                        'Authorization' => 'App 86d364fa1b91981d72f42ca70a364288-7d6874da-92ac-4447-b2c4-9a79312f250a'
                    ]
                ]);

                $smsPayload = [
                    "message"       => "Hongera PIN yako imebadilishwa. \nIkiwa hukubali mabadiliko haya, tafadhali wasiliana na huduma kwa wateja mara moja.",
                    "source_addr"   => "APeF",
                    "phone_numbers" => [$sessionData['msisdn']]
                ];
                try {
                    Log::info("Sending PIN Change SMS to user: " . $sessionData['msisdn']);
                    $smsClient->post('https://engage.mojaone.co.tz/client/send', [
                        'json' => $smsPayload
                    ]);
                } catch (\Exception $e) {
                    Log::error("Failed to log PIN Change SMS dispatch: " . $e->getMessage());
                }
                return $this->buildResponse($response->prompt_text , 'FB');
            default:
                return $this->handleUnknownInput($sessionData);
        }
    }

    public function sendToJGD($endpoint, $data) {
        Log::info("Now Sending data to JGD endpoint: $endpoint", $data);
        // Get token
        $tokenResponse = $this->getToken();
        $token = json_decode($tokenResponse)->data->accessToken ?? null;

        if (!$token) {
            Log::error("Failed to retrieve access token from JGD.");
            return null;
        }

        Log::info("Token Retrieved: $token");

        try {

            $client = new Client([
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $token
                ]
            ]);

            switch ($endpoint) {

                case 'createAccount':

                    Log::info("Investor ID Number: " . $data['idNumber']);
                    Log::info("Creating Investor at JGD service");

                    // ---------------------------------------------
                    // 1. CREATE INVESTOR
                    // ---------------------------------------------
                    $response = $client->post(
                        'https://apefapi.dev.juzgodigital.com/api/ussd/create-investor',
                        ['json' => $data]
                    );

                    $investor = json_decode($response->getBody(), true);

                    Log::info("Investor Creation Response", $investor);


                    // check if $data is arrary
                    if (!is_array($data)) {
                        Log::error("JGD investor creation data is not an array", ['response' => $investor]);
                        // convert json to array
                        $data = json_decode(json_encode($data), true);
                    }

                    if (empty($data['idNumber'])) {
                        Log::error("JGD investor creation missing idNumber", ['response' => $investor]);
                        return null;
                    }

                    $idNumber = $data['idNumber'];

                    // ---------------------------------------------
                    // 2. CREATE ACCOUNT
                    // ---------------------------------------------
                    Log::info("Creating Account for Investor");

                    $accountPayload = [
                        'idNumber'    => $idNumber,
                        'productCode' => 'PDT001'
                    ];

                    $responseAccount = $client->post(
                        'https://apefapi.dev.juzgodigital.com/api/ussd/create-account',
                        ['json' => $accountPayload]
                    );

                    $accountResult = json_decode($responseAccount->getBody(), true);

                    
                    $newInvestor = new Investor();
                    $newInvestor->firstName     = $data['firstName'];
                    $newInvestor->middleName    = $data['middleName'] ?? null;
                    $newInvestor->lastName      = $data['lastName'];
                    $newInvestor->phone         = $data['phoneNumber'];
                    $newInvestor->email         = $data['email'] ?? null;
                    $newInvestor->idNumber      = $data['idNumber'];
                    // generate random 6 digit otp
                    $otp = rand(1000, 9999);
                    $newInvestor->otp = $otp;
                    // set pin to null
                    $newInvestor->pin = null;
                    $newInvestor->save();

                    

                    Log::info("Investor record created in local database", ['investor_id' => $newInvestor->id]);

                    Log::info("Account Creation Response", $accountResult);
                    Log::info("Investor Data Saved Locally", $newInvestor->toArray());

                    // ---------------------------------------------
                    // 3. SEND WELCOME SMS VIA MOJAONE
                    // ---------------------------------------------
                    Log::info("Sending Welcome SMS to user");

                    $smsClient = new Client([
                        'headers' => [
                            'Api-Key'       => 'dfcc714a-ce73-4a53-ab92-e34117d77dcb',
                            'Content-Type'  => 'application/json',
                            'Authorization' => 'App 86d364fa1b91981d72f42ca70a364288-7d6874da-92ac-4447-b2c4-9a79312f250a'
                        ]
                    ]);

                    $smsPayload = [
                        "message"       => "Asante kwa Kujiunga na APeF. Akaunti yako imefanikiwa kuundwa. Nambari ya Akaunti: " . ($accountResult['data']['accountNumber'] ?? 'N/A') . ". Karibu! \n Piga *150*74#->Akaunti->Badili PIN ili kubadili PIN yako!. \n PIN yako ya mara moja ni: ".$newInvestor->otp,
                        "source_addr"   => "APeF",
                        "phone_numbers" => [$data['phoneNumber']]
                    ];

                    $smsClient->post('https://engage.mojaone.co.tz/client/send', [
                        'json' => $smsPayload
                    ]);

                    // ---------------------------------------------
                    // 4. RETURN RESULT
                    // ---------------------------------------------
                    return $responseAccount->getBody()->getContents();
                default:
                    Log::error("Unknown JGD endpoint: {$endpoint}");
                    return null;
            }

        } catch (\Exception $e) {
            Log::error("JGD ($endpoint) failed", [
                'error' => $e->getMessage(),
                // 'trace' => $e->getTraceAsString()
            ]);


            return null;
        }
    }

    private function getToken()
    {
        // Implement the logic to get token from JGD service
        Log::info("Getting token from JGD service");
        $client = new Client();

        try {
            $response = $client->post('https://apefapi.dev.juzgodigital.com/api/ussd/login', [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    "ussdUser" => "ussd_user",
                    "secretKey" => "A9F3K7X1P4B6T2Q8"
                ]
            ]);

            return $response->getBody()->getContents();
        } catch (\Exception $e) {
            Log::error("JGD token fetch failed: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Handle new investor registration flow
     */
    private function handleNewInvestorRegistration($input, $sessionData, $promptResponse)
    {
        // $registrationData = $sessionData['registration_data'] ?? [];
        Log::info("Current Session Data " . json_encode($sessionData));
        if (empty($sessionData['data'])) {
            $step = 'new_investor_name';
            $registrationData = [];
        } else {
            $registrationData = $sessionData;
            $step = $sessionData['step'];
        }
        Log::info("Current Registration Data" . json_encode($registrationData));

        switch ($step) {
            case 'new_investor_name':
                // inf input has 3 names
                if (str_word_count($input) < 3) {
                    $message = "Tafadhali ingiza majina kamili (Angalau majina matatu).";
                    return $this->buildResponse($message);
                }

                $response = Prompt::find($promptResponse->respons_prompt_id);
                $registrationData['data']['full_name'] = $input;
                $message = $response->prompt_text;
                $registrationData['step'] = "new_investor_nida";
                $this->updateSession($sessionData['session_id'], $registrationData);
                Log::info("stored Data in Full Name " . $input);
                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message);
            case 'new_investor_nida':

                // check if input is numeric and if input chatacter count == to 20
                if (!is_numeric($input) || strlen($input) != 20) {
                    $message = "Nambari ya Kitambulisho cha Taifa si sahihi. Tafadhali ingiza nambari halali ya Kitambulisho cha Taifa yenye tarakimu 20.";
                    return $this->buildResponse($message);
                }
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $registrationData['data']['national_id'] = $input;
                $message = $response->prompt_text;
                $registrationData['step'] = "new_investor_dob";
                $this->updateSession($sessionData['session_id'], $registrationData);
                Log::info("stored Data in NIDA");

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message);
            case 'new_investor_dob':
                // validate date format 20/12/1990 (dd/mm/yyyy)
                if (!preg_match('/^(0[1-9]|[12][0-9]|3[01])\/(0[1-9]|1[0-2])\/(19|20)\d\d$/', $input)) {
                    $message = "Tarehe ya Kuzaliwa si sahihi. Tafadhali ingiza tarehe kwa muundo wa DD/MM/YYYY.";
                    return $this->buildResponse($message);
                }
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $registrationData['data']['investor_dob'] = $input;
                Log::info("stored Data in DOB");
                $message = $response->prompt_text;
                $registrationData['step'] = "new_investor_type";
                $this->updateSession($sessionData['session_id'], $registrationData);

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message);
            case 'new_investor_type':
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $registrationData['data']['investor_type'] = $input;
                $message = $response->prompt_text;
                $this->updateSession($sessionData['session_id'], $registrationData);
                Log::info("stored Data in Fund");

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();
                $this->saveNewInvestor($registrationData, $session->text_to);
                $this->clearSession($sessionData['session_id']);
                return $this->buildResponse($message ,'FB');
            // case 'complete_registration':
            default:
                return $this->handleUnknownInput($sessionData);
        }
    }

    /**
     * View balance method
     */
    private function viewBalance($sessionData, $input, $promptResponse)
    {
        // $balanceData = $sessionData['registration_data'] ?? [];
        Log::info("Current Session Data " . json_encode($sessionData));
        if (empty($sessionData['data'])) {
            $step = 'get_account';
            $balanceData = [];
        } else {
            $balanceData = $sessionData;
            $step = $sessionData['step'];
        }
        Log::info("Current Balamce Data" . json_encode($balanceData));

        switch ($step) {
            case 'get_account':
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $balanceData['data']['account'] = $input;
                $message = $response->prompt_text;
                $balanceData['step'] = "get_pin";
                // dd($sessionData);
                $this->updateSession($sessionData['session_id'], $balanceData);
                Log::info("stored Data in Account " . $input);
                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message);

            case 'get_pin':
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $balanceData['data']['pin'] = $input;
                $message = $response->prompt_text;
                // $balanceData['step'] = "new_investor_dob";
                $this->updateSession($sessionData['session_id'], $balanceData);
                Log::info("stored Data in PIN ");

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message ,'FB');
            default:
                return $this->handleUnknownInput($sessionData);
        }
    }

    /*
     * Procces Top Ups
     */
    private function processTopUp($sessionData, $input, $promptResponse)
    {

        Log::info("Current Session Data " . json_encode($sessionData));
        if (empty($sessionData['data'])) {
            $step = 'get_account';
            $balanceData = [];
        } else {
            $balanceData = $sessionData;
            $step = $sessionData['step'];
        }
        Log::info("Current Balamce Data" . json_encode($balanceData));

        switch ($step) {
            case 'get_account':
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $balanceData['data']['account'] = $input;
                $message = $response->prompt_text;
                $balanceData['step'] = "get_pin";
                // dd($sessionData);
                $this->updateSession($sessionData['session_id'], $balanceData);
                Log::info("stored Data in Account " . $input);
                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message);

            case 'get_pin':
                $response = Prompt::find($promptResponse->respons_prompt_id);
                $balanceData['data']['pin'] = $input;
                $message = $response->prompt_text;
                // $balanceData['step'] = "new_investor_dob";
                $this->updateSession($sessionData['session_id'], $balanceData);
                Log::info("stored Data in PIN ");

                $session = new ussdSession();
                $session->session_id = $sessionData['session_id'];
                $session->text_from = 'apef';
                $session->text_to = $sessionData['msisdn'];
                $session->input = $response->id;
                $session->message_type = 'text';
                $session->created_at = now();
                $session->save();

                return $this->buildResponse($message, 'FB');
            default:
                return $this->handleUnknownInput($sessionData);
        }
    }

    /**
     * Handle unknown input
     */
    private function handleUnknownInput($sessionData)
    {
        $message = "Invalid option selected. Please try again.";

        return [
            'message' => $message,
            'freeflow' => 'FC',
            'session_data' => $sessionData
        ];
    }

    /**
     * Save new investor to database
     */
    private function saveNewInvestor($registrationData, $msisdn)
    {
        // Implement your investor registration logic here
        // This is a placeholder for actual implementation
        Log::info('New investor registration: ', [
            'msisdn' => $msisdn,
            'data' => $registrationData
        ]);

        return true;
    }

    /**
     * Initialize session
     */
    private function initializeSession($sessionId, $msisdn)
    {
        $this->currentSession = [
            'session_id' => $sessionId,
            'msisdn' => $msisdn,
            // 'last_prompt_id' => null,
            // 'step' => 'main_menu',
            'created_at' => now()
        ];
        Log::info("Session Initialized: ", $this->currentSession);

        // $session = new ussdSession();
        // $session->session_id = $sessionId;
        // $session->text_from = 'apef';
        // $session->text_to = $msisdn;
        // $session->input = '*150*74#';
        // $session->message_type = 'text';
        // $session->created_at = now();
        // $session->save();
        // Store session in cache for 5 minutes
        Cache::put('ussd_session_' . $sessionId, $this->currentSession, 300);
    }

    /**
     * Authenticate USSD request
     */
    private function authenticate($login, $password)
    {
        // Implement your authentication logic here
        // For now, using basic authentication from config
        $validLogin = config('ussd.auth.login', 'test');
        $validPassword = config('ussd.auth.password', 'test123');

        return $login === $validLogin && $password === $validPassword;
    }

    /**
     * Get session data
     */
    private function getSessionData($sessionId)
    {
        return Cache::get('ussd_session_' . $sessionId, []);
    }

    /**
     * Build API response
     */
    private function buildResponse($message, $freeflow = 'FC')
    {

        if (app()->environment('local')) {
            return $message;
        } else {
            // Format current date and time to "Date: Wed, 10 Mar 2009 15:42:43 GMT"
            $datetime = gmdate("D, d M Y H:i:s") . " GMT";
            return response($message, 200)
                ->header('Content-Type', 'text/plain; charset=UTF-8')
                ->header('Date', $datetime)
                ->header('Connection','close')
                ->header('Vary','Accept-Encoding')
                ->header('Freeflow', $freeflow);
        }
    }

    /**
     * Clear session data
     */
    private function clearSession($sessionId)
    {
        Cache::forget('ussd_session_' . $sessionId);
    }

    /**
     * Update session data
     */
    private function updateSession($sessionId, $data)
    {
        $sessionData = $this->getSessionData($sessionId);
        $updatedData = array_merge($sessionData, $data);
        Log::info("Session Updated" . json_encode($updatedData));
        Cache::put('ussd_session_' . $sessionId, $updatedData, 300);
    }
}
