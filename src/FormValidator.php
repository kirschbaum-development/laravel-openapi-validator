<?php

namespace Kirschbaum\OpenApiValidator;

use cebe\openapi\spec\MediaType;
use League\OpenAPIValidation\PSR7\Validators\BodyValidator\FormUrlencodedValidator;
use Psr\Http\Message\MessageInterface;

/**
 * Validates form fields with the types the test passed. A raw form body turns every value into a string, and
 * the parent only casts simple top-level fields back, so it rejects valid numbers and booleans anywhere else.
 *
 * @internal
 */
final class FormValidator extends FormUrlencodedValidator
{
    private $fields;

    public function __construct(MediaType $mediaTypeSpec, string $contentType, array $fields)
    {
        parent::__construct($mediaTypeSpec, $contentType);

        $this->fields = $fields;
    }

    protected function parseUrlencodedData(MessageInterface $message): array
    {
        return $this->fields;
    }
}
