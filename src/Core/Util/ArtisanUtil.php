<?php

namespace ModStart\Core\Util;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ArtisanUtil
{
    /**
     * 执行 Artisan 命令并收集输出
     *
     * 不直接使用 Artisan::call + Artisan::output 的原因是 Laravel 的 Application::call
     * 会把 lastOutput 存到全局单例上，命令内部再调用 Artisan::call 时（如 modstart:module-install-all
     * 内部安装各模块）会覆盖外层命令的输出缓冲，导致外层命令的错误信息丢失。
     *
     * @param string $command
     * @param array $parameters
     * @return array [exitCode, output, exception]
     */
    public static function call($command, $parameters = [])
    {
        $commands = Artisan::all();
        if (!isset($commands[$command])) {
            return [-1, '', new \RuntimeException("Artisan command not found: $command")];
        }
        $input = new ArrayInput(array_merge(['command' => $command], $parameters));
        $output = new BufferedOutput();
        $exception = null;
        $exitCode = -1;
        try {
            $exitCode = $commands[$command]->run($input, $output);
        } catch (\Exception $e) {
            $exception = $e;
            $exitCode = -1;
        } catch (\Throwable $e) {
            $exception = $e;
            $exitCode = -1;
        }
        $outputText = trim($output->fetch());
        return [$exitCode, $outputText, $exception];
    }
}
