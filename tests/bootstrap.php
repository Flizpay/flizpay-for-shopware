<?php declare(strict_types=1);
require dirname(__DIR__) . "/vendor/autoload.php";
if (getenv("SHOPWARE_ROOT")) {
    require getenv("SHOPWARE_ROOT") . "/vendor/autoload.php";
}
