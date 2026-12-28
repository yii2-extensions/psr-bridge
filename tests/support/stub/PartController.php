<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\web\{Controller, Response};
use yii2\extensions\psrbridge\tests\support\stub\di\Color;

/**
 * Controller stub whose action declares a parameter typed with a class.
 */
final class PartController extends Controller
{
    /**
     * @phpstan-return array{color: mixed}
     */
    public function actionIndex(Color|null $color): array
    {
        $this->response->format = Response::FORMAT_JSON;

        return ['color' => $color?->name];
    }
}
