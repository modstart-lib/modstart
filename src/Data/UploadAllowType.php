<?php


namespace ModStart\Data;

/**
 * 上传放行能力
 *
 * 上传入口默认不放行任何特殊能力，可信通道通过 $param['allows'] 显式声明。
 * 例：DataManager::upload($category, $filename, $content, $option, [
 *        'allows' => [UploadAllowType::ACTIVE_CONTENT],
 *     ]);
 *
 * 新增能力时在此登记常量并补进 all()，调用方按需开启，避免使用布尔开关逐个堆参数。
 */
class UploadAllowType
{
    /**
     * 放行浏览器 / 服务器可直接执行的活动内容（html、css、php 等）
     */
    const ACTIVE_CONTENT = 'activeContent';

    /**
     * 全部可用的放行能力
     * @return array
     */
    public static function all()
    {
        return [
            self::ACTIVE_CONTENT,
        ];
    }

    /**
     * 是否为合法的放行能力
     * @param string $allow
     * @return bool
     */
    public static function isValid($allow)
    {
        return in_array($allow, self::all());
    }
}
