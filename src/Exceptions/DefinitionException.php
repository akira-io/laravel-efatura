<?php

declare(strict_types=1);

namespace Akira\Efatura\Exceptions;

final class DefinitionException extends EfaturaException
{
    private function __construct(string $errorCode, string $message)
    {
        parent::__construct($errorCode, $message);
    }

    public static function negativeScale(int $scale): self
    {
        return new self('definition.negative_scale', \sprintf('Decimal scale must not be negative, %d given.', $scale));
    }

    public static function moneyScale(int $scale, int $maximum): self
    {
        return new self('definition.money_scale', \sprintf('Money scale must be between 0 and %d, %d given.', $maximum, $scale));
    }

    public static function roundingScale(int $scale): self
    {
        return new self('definition.rounding_scale', \sprintf('Rounded fiscal Money uses two decimal places, %d given.', $scale));
    }

    public static function catalogsUnavailable(): self
    {
        return new self('definition.catalogs_unavailable', 'Currency catalogs are resolved through the efatura service provider, which is not registered.');
    }

    public static function numericBound(string $bound, int $scale): self
    {
        return new self('definition.numeric_bound', \sprintf('Numeric bound "%s" must be a plain decimal within scale %d.', $bound, $scale));
    }

    public static function documentClass(string $class): self
    {
        return new self('definition.document_class', \sprintf('%s is not one of the nine official document classes.', $class));
    }

    public static function luhnPayload(string $payload): self
    {
        return new self('definition.luhn_payload', \sprintf('A Luhn payload must contain only ASCII digits, %d characters given.', mb_strlen($payload)));
    }

    public static function xmlName(string $name): self
    {
        return new self('definition.xml_name', \sprintf('An XML element or attribute name must be an NCName, %d characters given.', mb_strlen($name)));
    }

    public static function serializerType(string $serializer, string $document): self
    {
        return new self('definition.serializer_type', \sprintf('%s cannot serialize %s.', $serializer, $document));
    }

    public static function sequenceScope(): self
    {
        return new self(
            'definition.sequence_scope',
            'A sequence scope needs a Cabo Verde tax id, a fiscal year from 2021 to 2099 and a LED code from 1 to 99999.',
        );
    }

    public static function storedPreparation(string $field): self
    {
        return new self('definition.stored_preparation', \sprintf('The stored prepared document has no valid %s.', $field));
    }

    public static function sequencesInUse(string $table): self
    {
        return new self('definition.sequences_in_use', \sprintf('The %s table still holds fiscal sequence counters and is not dropped.', $table));
    }

    public static function submissionEntry(string $identifier): self
    {
        return new self('definition.submission_entry', \sprintf('The submission holds no entry for %s.', $identifier));
    }

    public static function transportEndpoint(): self
    {
        return new self('definition.transport_endpoint', 'A fiscal request needs an HTTP client profile with a base URL.');
    }

    public static function transportDriver(string $name): self
    {
        return new self('definition.transport_driver', \sprintf('%s is not a transport driver; use middleware or platform.', $name));
    }

    public static function credentialsSerialization(): self
    {
        return new self('definition.credentials_serialization', 'Signing credentials hold a private key and cannot be serialized.');
    }

    public static function tokenSerialization(): self
    {
        return new self('definition.token_serialization', 'An access token is a secret and cannot be serialized.');
    }

    public static function secretSerialization(): self
    {
        return new self('definition.secret_serialization', 'A secret cannot be serialized.');
    }

    public static function configurationSerialization(): self
    {
        return new self('definition.configuration_serialization', 'Configuration holds secrets and cannot be serialized.');
    }

    public static function selfBillingNotQueued(): self
    {
        return new self(
            'definition.self_billing_not_queued',
            'The fake transport holds no self-billing answer; queue one with grantSelfBilling() or refuseSelfBilling().',
        );
    }
}
