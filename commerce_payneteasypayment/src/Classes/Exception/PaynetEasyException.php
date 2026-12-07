<?php

namespace Drupal\commerce_payneteasypayment\Classes\Exception;

class PaynetEasyException extends \Exception
{
    private array $context = [];

    /**
     * TRUE when the request was sent and no usable answer came back: the gateway
     * may have processed it. FALSE when it could not leave (name not found, no
     * connection, TLS failure) or the gateway refused it.
     */
    private bool $requestLeft = true;

    public function __construct(
        string $message,
        array $context = [],
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        $this->context = $context;
        parent::__construct($message, $code, $previous);
    }

    public function getContext(): array
    {
        return $this->context;
    }

    public function setRequestLeft(bool $left): self
    {
        $this->requestLeft = $left;
        return $this;
    }

    public function isRequestLeft(): bool
    {
        return $this->requestLeft;
    }
}
