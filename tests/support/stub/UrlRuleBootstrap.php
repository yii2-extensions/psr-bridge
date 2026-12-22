<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\base\BootstrapInterface;
use yii\web\UrlManager;

/**
 * Bootstrap stub that adds one URL rule, as a module that registers its own routes on every bootstrap does.
 */
final class UrlRuleBootstrap implements BootstrapInterface
{
    /**
     * @param \yii\base\Application $app Application currently bootstrapping.
     */
    public function bootstrap($app): void
    {
        $urlManager = $app->get('urlManager');

        if ($urlManager instanceof UrlManager) {
            $urlManager->addRules(['module/<id:\d+>' => 'site/update'], false);
        }
    }
}
