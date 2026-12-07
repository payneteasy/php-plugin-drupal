<?php

namespace Drupal\commerce_payneteasypayment\Classes\Api;

use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;

class PaynetApi
{
    protected $url = 'paynet/api/v2/';

    public function __construct() {}

    public function saleForm($data, $action_url, $endpoint)
    {
        return $this->curlRequestHandler('sale-form/' . $endpoint, $data, $action_url);
    }

    public function saleDirect($data, $action_url, $endpoint)
    {
        return $this->curlRequestHandler('sale/' . $endpoint, $data, $action_url);
    }

    public function status($data, $action_url, $endpoint)
    {
        return $this->curlRequestHandler('status/' . $endpoint, $data, $action_url);
    }

    /**
     * TRUE when the answer is an error answer of the gateway: the request was refused.
     */
    public static function isErrorAnswer(array $response): bool
    {
        return in_array(trim((string) ($response['type'] ?? '')), ['error', 'validation-error'], TRUE);
    }

    public function return($data, $action_url, $endpoint)
    {
        return $this->curlRequestHandler('return/' . $endpoint, $data, $action_url);
    }

    protected function curlRequestHandler($action, $data, $action_url)
    {
        $curl = curl_init(rtrim((string) $action_url, '/') . '/' . $this->url . $action);
        curl_setopt_array($curl, array
        (
            CURLOPT_HEADER         => 0,
            CURLOPT_USERAGENT      => 'Payneteasy-Client/1.0',
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => 1,
            CURLOPT_POST           => 1,
            CURLOPT_RETURNTRANSFER => 1,
            // A request must end before the order lock (30 s) expires
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 25,
        ));

        // Only https: a gateway url saved before the settings required https is not used over http
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($curl, CURLOPT_PROTOCOLS_STR, 'https');
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS_STR, 'https');
        } else {
            curl_setopt($curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        }

        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
        $response = curl_exec($curl);

        $left = TRUE;
        if(curl_errno($curl))
        {
            $error_message  = 'Error occurred: ' . curl_error($curl);
            $error_code     = curl_errno($curl);
            // The request has left only when the connection (with TLS) was ready before the failure
            $left = !in_array($error_code, [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT,
                    CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, 60, CURLE_SSL_CACERT_BADFILE,
                    CURLE_URL_MALFORMAT, CURLE_UNSUPPORTED_PROTOCOL], TRUE)
                && (float) curl_getinfo($curl, CURLINFO_PRETRANSFER_TIME) > 0;
        }
        elseif(curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200)
        {
            $error_code     = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error_message  = "Error occurred. HTTP code: '{$error_code}'";
            // A server error says nothing about the request; any other code is a refusal
            $left = $error_code >= 500;
        }

        if (PHP_VERSION_ID < 80000) {
            curl_close($curl);
        }

        if (!empty($error_message))
        {
            throw (new PayneteasyException($error_message, [
                'response' => $error_code
            ]))->setRequestLeft($left);
        }

        if(empty($response))
        {
            throw new PayneteasyException('Host response is empty', [
                'response' => $response
            ]);
        }

        $responseFields = array();
        parse_str($response, $responseFields);

        // The gateway separates fields with "\n&", so every value ends with a line break
        return array_map(function ($value) {
            return is_string($value) ? trim($value) : $value;
        }, $responseFields);
    }
}
