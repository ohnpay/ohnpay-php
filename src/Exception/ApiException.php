<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** The Merchant API answered with an error. The request ID is what Ohnpay support asks for. */
class ApiException extends OhnPayException
{
    private int $status;

    private string $errorCode;

    private ?string $requestId;

    /** @var mixed */
    private $details;

    private ?int $retryAfterSeconds;

    /** @param mixed $details */
    public function __construct(
        string $message,
        int $status,
        string $errorCode,
        ?string $requestId = null,
        $details = null,
        ?int $retryAfterSeconds = null
    ) {
        parent::__construct($message);

        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->requestId = $requestId;
        $this->details = $details;
        $this->retryAfterSeconds = $retryAfterSeconds;
    }

    /** HTTP status of the answer. */
    public function getStatus(): int
    {
        return $this->status;
    }

    /** Ohnpay's error code, such as `VALIDATION_ERROR`. New codes may appear without a new API version. */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * Field errors of `VALIDATION_ERROR`, or whatever the API sends for other codes.
     *
     * @return mixed
     */
    public function getDetails()
    {
        return $this->details;
    }

    /** Seconds from the `Retry-After` header, or null when the answer had none. */
    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
