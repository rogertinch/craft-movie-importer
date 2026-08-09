<?php

namespace tinch\movieimporter\tests\Integration\Support;

use yii\web\BadRequestHttpException;

/**
 * Minimal stand-in for craft\web\Request, assigned to $controller->request.
 * Only the methods the plugin's controllers actually read are implemented.
 * The public $isCpRequest property mirrors getIsCpRequest() because
 * craft\web\Controller::asSuccess() reads the property form ($this->request->isCpRequest).
 */
final class FakeRequest
{
    public bool $isCpRequest;

    /** @param array<string,mixed> $bodyParams */
    public function __construct(
        private array $bodyParams = [],
        private bool $acceptsJson = true,
        private bool $isPost = true,
        bool $isCpRequest = false,
    ) {
        $this->isCpRequest = $isCpRequest;
    }

    public function getIsPost(): bool
    {
        return $this->isPost;
    }

    public function getAcceptsJson(): bool
    {
        return $this->acceptsJson;
    }

    public function getIsOptions(): bool
    {
        return false;
    }

    public function getIsCpRequest(): bool
    {
        return $this->isCpRequest;
    }

    public function getBodyParam(string $name, mixed $default = null): mixed
    {
        return $this->bodyParams[$name] ?? $default;
    }

    public function getRequiredBodyParam(string $name): mixed
    {
        if (!array_key_exists($name, $this->bodyParams)) {
            throw new BadRequestHttpException("Request missing required body param: {$name}");
        }
        return $this->bodyParams[$name];
    }
}
