<?php
namespace Anil\EPay\Exceptions;


use Exception;

class EsewaException extends Exception
{
    public static function invalidSecretKey(): static
    {
        return new static('Invalid secret key provided.', 401, null);
    }

    public static function invalidPublicKey(): static
    {
        return new static('Invalid public key provided.');
    }

    public static function invalidInitiateUrl(): static
    {
        return new static('Invalid initiate url provided.');
    }

    public static function invalidVerifyUrl(): static
    {
        return new static('Invalid verify url provided.');
    }

    public static function invalidReturnUrl(): static
    {
        return new static('Invalid return url provided.');
    }

    public static function invalidWebsiteUrl(): static
    {
        return new static('Invalid website url provided.');
    }

    public static function invalidTransactionId(): static
    {
        return new static('Invalid transaction id provided.');
    }

    public static function invalidAmount(): static
    {
        return new static('Invalid amount provided.');
    }

    public static function invalidProductUrl(): static
    {
        return new static('Invalid product url provided.');
    }

    public static function invalidProductName(): static
    {
        return new static('Invalid product name provided.');
    }

    public static function invalidProductIdentity(): static
    {
        return new static('Invalid product identity provided.');
    }

    public static function invalidProductUrlAndName(): static
    {
        return new static('Invalid product url and name provided.');
    }

    public static function invalidProductUrlAndIdentity(): static
    {
        return new static('Invalid product url and identity provided.');
    }

    public static function invalidProductNameAndIdentity(): static
    {
        return new static('Invalid product name and identity provided.');
    }

    public static function invalidProductUrlAndNameAndIdentity(): static
    {
        return new static('Invalid product url, name and identity provided.');
    }
}
