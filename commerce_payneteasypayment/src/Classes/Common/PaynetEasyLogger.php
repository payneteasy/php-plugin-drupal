<?php

namespace Drupal\commerce_payneteasypayment\Classes\Common;

use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;
use Drupal\Core\File\FileSystemInterface;

class PaynetEasyLogger
{
    /**
     * Log level constants for messages.
     */
    const LOG_LEVEL_DEBUG = 'DEBUG';
    const LOG_LEVEL_ERROR = 'ERROR';

    /**
     * Context keys whose values must never be written to the log.
     */
    const SENSITIVE_KEYS = [
        'credit_card_number', 'card_number', 'number', 'cvv2', 'cvv', 'security_code', 'control_key',
        // Customer personal data
        'email', 'first_name', 'last_name', 'given_name', 'family_name', 'card_printed_name',
        'address1', 'address_line1', 'city', 'locality', 'zip_code', 'postal_code', 'phone', 'ipaddress', '$address',
    ];

    /**
     * @var string The path to the log file.
     */
    private string $logFilePath = '';

    /**
     * @var array Options for customizing log messages.
     */
    private array $options = [
        'prepareAsJson' => true,
        'showCurrentDate' => true,
        'showLogLevel' => true,
        'additionalCommonText' => ''
    ];

    /**
     * @var array Custom log recording functions for different log levels.
     */
    private array $customRecordings = [];

    /**
     * @var PaynetEasyLogger|null Singleton instance.
     */
    private static ?self $instance = null;


    /**
     * Private constructor to prevent direct instantiation.
     */
    private function __construct() {}


    /**
     * Get the singleton instance of the logger.
     *
     * @return self The logger instance.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }


    /**
     * Get the log directory, outside the web root.
     *
     * Only the private file system is used. Without it there is no safe place
     * for the log, so nothing is logged.
     *
     * @return string The log directory URI, or an empty string.
     */
    public static function getLogDirectory(): string
    {
        if (!\Drupal::service('stream_wrapper_manager')->isValidScheme('private')) {
            return '';
        }
        $directory = 'private://payneteasy';
        if (!\Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
            return '';
        }

        return $directory;
    }


    /**
     * The log file of the current day.
     *
     * @return string The log file URI, or an empty string when nothing can be logged.
     */
    public static function getLogFile(): string
    {
        $directory = self::getLogDirectory();

        return $directory === '' ? '' : $directory . '/payneteasy-' . date('d-m-Y') . '.log';
    }


    /**
     * Set the log file path.
     *
     * @param string $filePath The path to the log file.
     *
     * @return self
     */
    public function setLogFilePath(string $filePath = ''): self
    {
        // An empty path turns the file log off
        $this->logFilePath = $filePath;
        if ($filePath !== '') {
            $this->createLogDirectory();
        }

        return $this;
    }


    /**
     * Set an option for customizing log messages.
     *
     * @param string $option The option to set ('prepareAsJson', 'showLogLevel', or 'showCurrentDate').
     * @param mixed $value The value to set for the option.
     *
     * @return self
     */
    public function setOption(string $option, $value): self
    {
        if (array_key_exists($option, $this->options)) {
            $this->options[$option] = $value;
        }

        return $this;
    }


    /**
     * Set a custom log recording function for a specific log level.
     *
     * @param callable $fnc The custom log recording function.
     * @param string $logLevel The log level for which the function is set.
     *
     * @return self
     */
    public function setCustomRecording(callable $fnc, string $logLevel): self
    {
        $this->customRecordings[$logLevel] = $fnc;

        return $this;
    }


    /**
     * Log a message with the specified log level.
     *
     * @param string $message The log message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return void
     */
    private function log(string $message, string $logLevel): void
    {
        try {
            if (isset($this->customRecordings[$logLevel]) && is_callable($this->customRecordings[$logLevel])) {
                $customFunc = $this->customRecordings[$logLevel];
                $customFunc($message);
            } else {
                $this->writeToFile($message);
            }
        } catch (\Exception | PaynetEasyException $e) {
            // Handle a file write error
            error_log($e->getMessage());
        }
    }


    /**
     * Plain write to the file.
     *
     * @param string $message The log message.
     *
     * @return void
     */
    public function writeToFile(string $message)
    {
        if ($this->logFilePath === '') {
            // No log file: the message is skipped
            return;
        }
        $result = file_put_contents($this->logFilePath, $message . PHP_EOL, FILE_APPEND);
        if ($result === false) {
            throw new PaynetEasyException('Не удалось выполнить запись в файл логирования.');
        }
    }


    /**
     * Prepare a log message with optional context and log level.
     *
     * @param string $message The log message.
     * @param array $context Optional context data to log with the message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return string The prepared log message.
     */
    private function prepareMessage(string $message, array $context, string $logLevel): string
    {
        $resultMessage = '';

        if ($this->options['showCurrentDate']) {
            $resultMessage .= '[' . date('Y-m-d H:i:s') . '] ';
        }

        if ($this->options['showLogLevel']) {
            $resultMessage .= $logLevel . ' ';
        }

        if (!empty($this->options['additionalCommonText'])) {
            $resultMessage .= (string) $this->options['additionalCommonText'] . ' ';
        }

        $resultMessage .= $this->maskSensitiveData($message);

        if (!empty($context) && is_array($context)) {
            $context = $this->maskSensitiveData($context);
            $resultMessage .= ' Context: ' . PHP_EOL;
            $resultMessage .= $this->options['prepareAsJson'] ? json_encode($context, JSON_UNESCAPED_UNICODE) : print_r($context, true);
        }

        return $resultMessage;
    }


    /**
     * Mask card data (PAN, CVV) and secrets before they reach the log.
     *
     * @param mixed $data The message or context data.
     *
     * @return mixed The masked data.
     */
    private function maskSensitiveData($data)
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                    $data[$key] = '***';
                } else {
                    $data[$key] = $this->maskSensitiveData($value);
                }
            }
        } elseif (is_string($data)) {
            // Anything that looks like a card number keeps only BIN and last 4.
            $data = preg_replace('/\b(\d{6})\d{3,9}(\d{4})\b/', '$1******$2', $data);
        }

        return $data;
    }


    /**
     * Log a debug message with optional context.
     *
     * @param string $message The debug message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function debug(string $message, array $context = []): void
    {
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_DEBUG);
        $this->log($message, self::LOG_LEVEL_DEBUG);
    }


    /**
     * Log an error message with optional context.
     *
     * @param string $message The error message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function error(string $message, array $context = []): void
    {
        $text = $this->maskSensitiveData($message);
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_ERROR);
        $this->log($message, self::LOG_LEVEL_ERROR);

        // The file log needs a private file system: the errors are also kept in the site log
        try {
            if (class_exists('\Drupal', false)) {
                \Drupal::logger('commerce_payneteasypayment')->error('@message', ['@message' => $text]);
            }
        } catch (\Throwable $e) {
            // A failed log write must not break the payment
        }
    }


    /**
     * Create the log directory if it does not exist.
     *
     * @return void
     */
    private function createLogDirectory(): void
    {
        $logDirectory = dirname($this->logFilePath);
        if (!is_dir($logDirectory) && !@mkdir($logDirectory, 0700, true) && !is_dir($logDirectory)) {
            // No usable log directory: logging is skipped
            $this->logFilePath = '';
        }
    }
}
