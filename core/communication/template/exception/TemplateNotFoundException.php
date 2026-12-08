<?php
declare(strict_types=1);

namespace core\communication\template\exception;

use RuntimeException;

/**
 * 显式指定模板但未找到
 */
class TemplateNotFoundException extends RuntimeException
{
}
