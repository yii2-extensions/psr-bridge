<?php

declare(strict_types=1);

use yii\widgets\Pjax;

echo "<p>outside-before</p>\n";

Pjax::begin(['id' => 'pjax-list']);

echo "<p>inside-pjax</p>\n";

Pjax::end();

echo "<p>outside-after</p>\n";
