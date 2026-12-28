<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\http;

use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, StreamFactoryInterface};
use Yii;
use yii\base\InvalidConfigException;
use yii\di\NotInstantiableException;
use yii\web\Cookie;
use yii2\extensions\psrbridge\adapter\ResponseAdapter;

/**
 * Extends Yii response handling with PSR-7 response conversion.
 *
 * {@see ResponseAdapter} Yii response to PSR-7 response adapter.
 */
class Response extends \yii\web\Response
{
    /**
     * PSR-7 ResponseAdapter for bridging PSR-7 ResponseInterface with Yii Response component.
     */
    private ?ResponseAdapter $adapter = null;

    /**
     * Queues the current session ID, including rotation followed by an explicit close.
     */
    public function captureSessionCookie(): void
    {
        if (!Yii::$app->has('session', true)) {
            return;
        }

        $session = Yii::$app->getSession();
        $name = $session->getName();
        $id = $session->getId();
        $cookie = $this->cookies->get($name);

        // Preserve an explicit expiration instead of reviving a deleted session cookie.
        if ($cookie !== null && !$this->cookies->has($name)) {
            return;
        }

        if (
            $id === ''
            || (!$session->getIsActive() && (
                !Yii::$app instanceof Application
                || Yii::$app->state !== Application::STATE_END
                || ($cookie === null && $id === Yii::$app->request->getCookies()->getValue($name))
            ))
        ) {
            return;
        }

        $cookieParams = $session->getCookieParams();
        $cookieConfig = [
            'name' => $name,
            'value' => $id,
        ];
        $paramMapping = [
            'domain' => 'domain',
            'httponly' => 'httpOnly',
            'path' => 'path',
            'samesite' => 'sameSite',
            'secure' => 'secure',
        ];

        foreach ($paramMapping as $sessionKey => $configKey) {
            if (isset($cookieParams[$sessionKey])) {
                $cookieConfig[$configKey] = $cookieParams[$sessionKey];
            }
        }

        /** @var int|null $lifetime */
        $lifetime = $cookieParams['lifetime'] ?? null;

        if ($lifetime > 0) {
            $cookieConfig['expire'] = time() + $lifetime;
        }

        $this->cookies->add(new Cookie($cookieConfig));
    }

    /**
     * Closes the body stream created for {@see sendFile()} or {@see sendStreamAsFile()}, releasing its file handle.
     *
     * {@see Application::finalize()} calls it for application-managed responses, whether emission succeeded or not.
     * Does nothing when the response was not converted or carries no file stream.
     */
    public function closeStream(): void
    {
        $this->adapter?->closeFileStream();
    }

    /**
     * Completes the Yii response send lifecycle after the runtime emits the PSR-7 body.
     *
     * Triggers {@see EVENT_AFTER_SEND} and marks the response as sent, running the back half of {@see send()} that
     * {@see getPsr7Response()} intentionally defers. Returns immediately when the response is already sent.
     *
     * Call this after the PSR-7 response has been emitted so lazy body streams (such as {@see sendFile()} or
     * {@see sendStreamAsFile()}) are consumed before after-send handlers run.
     */
    public function completeSend(): void
    {
        if ($this->isSent) {
            return;
        }

        $this->trigger(self::EVENT_AFTER_SEND);

        $this->isSent = true;
    }

    /**
     * Converts the Yii Response component to a PSR-7 ResponseInterface instance.
     *
     * Triggers before-send and after-prepare, closes an active session after queuing its cookie, and delegates
     * conversion to {@see ResponseAdapter}. Does not emit bytes, trigger after-send, or mark the response sent.
     * Use {@see Application::finalize()} after emission for application-managed responses; for a response converted
     * outside {@see Application::handle()}, call {@see completeSend()} after successful emission.
     *
     * Requires the `request` component to be a bridge {@see Request}. Signs cookies with the
     * `enableCookieValidation` and `cookieValidationKey` settings it holds at the time of the call, as
     * {@see \yii\web\Response::send()} does.
     *
     * @throws InvalidConfigException   if the configuration is invalid or incomplete, or when cookie validation is
     *                                  enabled without a key.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     *
     * @return ResponseInterface PSR-7 ResponseInterface instance representing the current Yii Response.
     */
    public function getPsr7Response(): ResponseInterface
    {
        $this->trigger(self::EVENT_BEFORE_SEND);
        $this->prepare();
        $this->trigger(self::EVENT_AFTER_PREPARE);

        $this->captureSessionCookie();

        if (Yii::$app->has('session', true)) {
            Yii::$app->getSession()->close();
        }

        $request = Yii::$app->getRequest();

        return $this->createAdapter()->toPsr7($request->enableCookieValidation, $request->cookieValidationKey);
    }

    /**
     * Retrieves the PSR-7 ResponseAdapter instance for the current Response.
     *
     * Instantiates and returns a {@see ResponseAdapter} for bridging the Yii Response component with PSR-7
     * ResponseInterface.
     *
     * The adapter is created on first access and cached for subsequent calls, ensuring a single instance per Response
     * object.
     *
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     *
     * @return ResponseAdapter PSR-7 ResponseAdapter instance for the current Response.
     */
    private function createAdapter(): ResponseAdapter
    {
        return $this->adapter ??= new ResponseAdapter(
            $this,
            Yii::$container->get(ResponseFactoryInterface::class),
            Yii::$container->get(StreamFactoryInterface::class),
            Yii::$app->getSecurity(),
        );
    }
}
