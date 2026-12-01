<?php

final class ApiException extends RuntimeException
{
    public int $httpStatus;
    public array $extra;

    public function __construct(int $httpStatus, string $message, array $extra = [])
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->extra = $extra;
    }
}
