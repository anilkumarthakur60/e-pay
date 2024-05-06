<?php

namespace Anil\EPay\Exceptions;

use Exception;

class KhaltiException extends Exception
{
    public static function configReturnUrlBlank(): static
    {
        return new static('Return URL is blank and not configured in .env file or khalti.php config file');
    }

    public static function configSecretKeyBlank(): static
    {
        return new static('Secret key is blank and not configured in .env file or khalti.php config file');
    }

    public static function configInitiateUrlBlank(): static
    {

        return new static('Initiate URL is blank and not configured in .env file or khalti.php config file');
    }

    public static function configWebsiteUrlBlank(): static
    {
        return new static('Website URL is blank and not configured in .env file or khalti.php config file');

    }

    public static function initiateResponseReturnUrlError(array $response): static
    {
        return new static('Return URL Error: '.implode(', ', $response['return_url']));
    }

    public static function initiateResponseWebsiteUrlError($response): static
    {
        return new static('Website URL Error: '.implode(', ', $response['website_url']));

    }

    public static function initiateResponseAmountError($response): static
    {
        return new static('Amount Error: '.implode(', ', $response['amount']));

    }

    public static function initiateResponsePurchaseOrderIdError($response): static
    {
        return new static('Purchase Order ID Error: '.implode(', ', $response['purchase_order_id']));

    }

    public static function initiateResponsePurchaseOrderNameError($response): static
    {
        return new static('Purchase Order Name Error: '.implode(', ', $response['purchase_order_name']));

    }
}
