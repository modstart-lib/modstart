<?php


namespace ModStart\Data;


use Illuminate\Support\Facades\Input;
use Illuminate\Support\Str;
use ModStart\Admin\Model\Data;
use ModStart\Admin\Model\DataTemp;
use ModStart\Core\Assets\AssetsUtil;
use ModStart\Core\Dao\ModelUtil;
use ModStart\Core\Exception\BizException;
use ModStart\Core\Input\InputPackage;
use ModStart\Core\Input\Response;
use ModStart\Core\Util\ArrayUtil;
use ModStart\Core\Util\EnvUtil;
use ModStart\Core\Util\FileUtil;
use ModStart\Core\Util\LogUtil;
use ModStart\Core\Util\PathUtil;
use ModStart\Core\Util\SerializeUtil;
use ModStart\Data\Event\DataDeletedEvent;
use ModStart\Data\Event\DataFileUploadedEvent;
use ModStart\Data\Storage\FileDataStorage;
use ModStart\Data\Support\DummyUploadedFile;
use ModStart\Misc\Html\Purifier;

/**
 * Class DataManager
 * @package ModStart\Data
 *
 * @example
 * 测试新存储
 * var_dump(DataManager::upload('file', 'test111.txt', 'test', ['driver' => 'DataStorage_DataSFtp']));
 */
class DataManager
{
    /** @var AbstractDataStorage[] */
    private static $storages = [];
    private static $config = null;

    /**
     * 浏览器或服务器可直接执行的活动内容扩展名
     *
     * 上传文件最终落在 public/ 下，由 Web 服务器按扩展名直接返回：
     * php 等格式在服务器解析配置不当时会被执行（RCE），
     * 这类内容默认不允许通过通用上传入口写入。
     * HTML/SVG 是否允许由上传扩展名配置控制，内容过滤由 data.uploadConfig 控制。
     */
    private static $activeContentExtensions = [
        'css',
        'php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'pht', 'phar',
        'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx', 'cgi', 'pl',
    ];

    /**
     * 是否为活动内容扩展名（浏览器或服务器可直接执行）
     *
     * @param string $extension
     * @return bool
     */
    public static function isActiveContentExtension($extension)
    {
        return in_array(strtolower($extension), self::$activeContentExtensions);
    }

    /**
     * 当前扩展名是否开启了上传内容过滤
     *
     * 对应 data.php 中的 uploadConfig.htmlUploadFilter / svgUploadFilter，
     * 默认开启，配置为 false 时关闭对应格式的内容过滤。
     *
     * @param string $extension
     * @return bool
     */
    private static function isUploadFilterEnabled($extension)
    {
        $extension = strtolower($extension);
        $config = config('data.uploadConfig', []);
        if (in_array($extension, ['html', 'htm', 'xhtml', 'xht', 'shtml', 'shtm'])) {
            return isset($config['htmlUploadFilter']) ? boolval($config['htmlUploadFilter']) : true;
        }
        if ('svg' === $extension) {
            return isset($config['svgUploadFilter']) ? boolval($config['svgUploadFilter']) : true;
        }
        return false;
    }

    /**
     * 判断上传参数是否显式放行了某项能力
     *
     * @param array $param 上传附加参数
     * @param string $allow UploadAllowType 中的能力值
     * @return bool
     */
    public static function isAllowed($param, $allow)
    {
        if (empty($param['allows'])) {
            return false;
        }
        $allows = is_array($param['allows']) ? $param['allows'] : [$param['allows']];
        return in_array($allow, $allows);
    }

    /**
     * 活动内容上传校验：默认拒绝，可信场景（如后台管理员）通过 $param['allows'] 放行
     *
     * @param string $extension
     * @param array $param
     * @return string|null 拒绝原因，允许时返回 null
     */
    private static function activeContentDenyMessage($extension, $param)
    {
        if (!self::isActiveContentExtension($extension)) {
            return null;
        }
        if (!self::isAllowed($param, UploadAllowType::ACTIVE_CONTENT)) {
            return L('File extension %s not permit', $extension);
        }
        LogUtil::info('DataManager.ActiveContentUpload', ['extension' => $extension]);
        return null;
    }

    public static function uploadConfig($category)
    {
        if (!is_array($category)) {
            $category = [$category];
        }
        $categoryConfigs = [];
        foreach ($category as $cat) {
            $categoryConfigs[$cat] = config('data.upload.' . $cat);
        }
        return [
            'chunkSize' => EnvUtil::env('uploadMaxSize'),
            'category' => $categoryConfigs,
        ];
    }

    /**
     * 从用户配置中获取文件上传相关配置
     * @return array|null
     */
    public static function getConfigOption()
    {
        static $option = null;
        if (null === $option) {
            $option ['driver'] = modstart_config('DataStorageDefaultDriver', '');
            if (empty($option['driver'])) {
                $option ['driver'] = DataStorageProvider::defaultEnabledDriver();
            }
            if (empty($option ['driver'])) {
                $option ['driver'] = app()->config->get('DataStorageDriver');
            }
            if (empty($option ['driver'])) {
                $option ['driver'] = 'DataStorage_DataFile';
                app()->bind('DataStorage_DataFile', function () {
                    return new FileDataStorage(null);
                });
            }
        }
        return $option;
    }

    /**
     * 上传频道参数（业务场景标记，如 ad / content），由上传地址的 channel 参数声明
     *
     * 声明后会写入 eventOpt.param.channel，供水印等上传后处理能力按频道过滤
     * @return array
     */
    public static function uploadChannelParam()
    {
        $channel = InputPackage::buildFromInput()->getTrimString('channel', '');
        $channel = preg_replace('/[^a-zA-Z0-9_\-]/', '', $channel);
        if (strlen($channel) > 32) {
            $channel = substr($channel, 0, 32);
        }
        if ('' === $channel) {
            return [];
        }
        return ['channel' => $channel];
    }

    public static function prepareOption($option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        if (null === self::$config) {
            self::$config = config('data.upload', []);
        }
        $hash = md5(SerializeUtil::jsonEncode($option));
        if (isset(self::$storages[$hash])) {
            return $option;
        }
        $map[$option['driver']] = app($option['driver']);
        self::$storages[$hash] = $map[$option['driver']];
        return $option;
    }

    /**
     * @param null $option
     * @return AbstractDataStorage
     * @throws BizException
     */
    public static function storage($option = null)
    {
        if (empty($option)) {
            $option = self::prepareOption();
        }
        $hash = md5(SerializeUtil::jsonEncode($option));
        BizException::throwsIf('Storage empty', !isset(self::$storages[$hash]));
        return self::$storages[$hash];
    }

    /**
     * 文件上传
     * @param $category string 上传分类
     * @param $input array 上传参数
     * @param $extra array 附加参数
     * @param $option null|array 上传驱动配置
     * @param $param array 其他参数
     * @return array
     * @throws \Exception
     */
    public static function uploadHandle($category, $input, $extra = [], $option = null, $param = [])
    {
        if (!empty($input['fileBase64'])) {
            $binary = @base64_decode($input['fileBase64']);
            if (empty($binary)) {
                return Response::generate(-1, 'fileBase64 decode fail');
            }
            unset($input['fileBase64']);
            $input['file'] = DummyUploadedFile::create($binary);
            InputPackage::mergeToInput('fileBase64', null);
            //LogUtil::info('DataManager.uploadHandle.fileBase64', [
            //    'chunkSize' => strlen($binary),
            //    'input' => $input,
            //]);
        }
        $action = empty($input['action']) ? '' : $input['action'];
        $file = [];
        foreach (['name', 'type', 'lastModifiedDate', 'size'] as $k) {
            if (!isset($input[$k])) {
                return Response::generate(-1, $k . ' empty');
            }
            if (!is_scalar($input[$k])) {
                return Response::generate(-1, 'Upload param ' . $k . ' invalid ( ' . gettype($input[$k]) . ' )');
            }
            $file[$k] = $input[$k] . '';
        }
        // 分片参数来自请求，各存储驱动会直接对它做 `$chunk + 1` 等算术运算。
        // PHP 7.1+ 对「数字开头带尾巴」的字符串（如 `0-1048575`、`1/5`、`12 MB`、`12abc`）
        // 会抛出 "A non-numeric value encountered" 告警，框架转为异常后即成 500 并上报。
        // 这里在入口统一校验并转为整型，非法值返回明确的业务错误，避免各驱动重复处理。
        foreach (['chunk', 'chunks'] as $k) {
            if (!isset($input[$k])) {
                continue;
            }
            if (!is_scalar($input[$k]) || !preg_match('/^\d+(\.0+)?$/', trim($input[$k] . ''))) {
                return Response::generate(-1, 'Upload param ' . $k . ' invalid ( ' . self::uploadParamDebugText($input[$k]) . ' )');
            }
            $input[$k] = intval($input[$k]);
        }
        if (!empty($input['md5'])) {
            $file['md5'] = $input['md5'];
            if (strlen($file['md5']) != 32 || !preg_match('/^[A-Za-z0-9]+$/', $file['md5'])) {
                return Response::generate(-1, 'md5 invalid');
            }
        }
        $file = array_merge($file, $extra);
        // 输入校验通过后再初始化存储驱动，非法请求不会触发云端驱动初始化
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        if (empty(self::$config[$category])) {
            return Response::generate(-2, 'Unknown category : ' . $category);
        }
        $config = self::$config[$category];
        if (strlen($file['name']) > $storage->repository()->maxFilenameByte()) {
            return Response::generate(-3, 'Filename too long ( max 200 bytes )');
        }
        $extension = FileUtil::extension($file['name']);
        if (!in_array($extension, $config['extensions'])) {
            if ($config['extensions'][0] != '*') {
                return Response::generate(-4, L('File extension %s not permit', $extension));
            }
        }
        $deny = self::activeContentDenyMessage($extension, $param);
        if (null !== $deny) {
            return Response::generate(-4, $deny);
        }
        if ($file['size'] > $config['maxSize']) {
            return Response::generate(-5, L('File Size Limit %s', FileUtil::formatByte($config['maxSize'])));
        }
        $callParam = [
            'category' => $category,
            'file' => $file,
            'param' => $param,
        ];
        if ('uploadEnd' == $action) {
            $ret = $storage->multiPartUploadEnd($callParam);
            return self::sanitizeMultiPartUploadResult($storage, $ret, $extension);
        }
        if ('init' == $action) {
            return $storage->multiPartInit($callParam);
        }
        $callParam['input'] = $input;
        $ret = $storage->multiPartUpload($callParam);
        $ret = self::sanitizeMultiPartUploadResult($storage, $ret, $extension);
        if (!empty($ret['data']['finished'])) {
            if (Input::get('fullPath', false)) {
                $ret['data']['preview'] = PathUtil::fixFull($ret['data']['preview']);
            }
        }
        return $ret;
    }

    /**
     * 分片上传/前端直传完成后的统一内容过滤
     *
     * HTML/SVG 按 data.uploadConfig 中的过滤开关处理，内置在文件上传链路中，
     * 避免各存储驱动重复实现。
     *
     * @param AbstractDataStorage $storage
     * @param array $ret
     * @param string $extension
     * @return array
     */
    private static function sanitizeMultiPartUploadResult($storage, $ret, $extension)
    {
        if (empty($ret['data']['finished'])) {
            return $ret;
        }
        if (!self::isUploadFilterEnabled($extension)) {
            return $ret;
        }
        $path = isset($ret['data']['path']) ? $ret['data']['path'] : '';
        if ('' === $path) {
            return $ret;
        }
        $content = $storage->get($path);
        if (null === $content || false === $content) {
            try {
                $storage->delete($path);
            } catch (\Exception $e) {
            }
            if (!empty($ret['data']['data']['id'])) {
                $storage->repository()->deleteTempById($ret['data']['data']['id']);
            }
            return Response::generate(-4, 'Upload filter read failed');
        }
        try {
            $clean = self::sanitizeDataContent($extension, $content);
        } catch (\Exception $e) {
            try {
                $storage->delete($path);
            } catch (\Exception $e2) {
            }
            if (!empty($ret['data']['data']['id'])) {
                $storage->repository()->deleteTempById($ret['data']['data']['id']);
            }
            return Response::generate(-4, $e->getMessage());
        }
        if ('' === $clean) {
            try {
                $storage->delete($path);
            } catch (\Exception $e) {
            }
            if (!empty($ret['data']['data']['id'])) {
                $storage->repository()->deleteTempById($ret['data']['data']['id']);
            }
            return Response::generate(-5, L('File content empty'));
        }
        if ($clean !== $content) {
            $storage->put($path, $clean);
            $size = strlen($clean);
            $md5 = md5($clean);
            if (!empty($ret['data']['data']['id'])) {
                ModelUtil::update(DataTemp::class, ['id' => $ret['data']['data']['id']], [
                    'size' => $size,
                    'md5' => $md5,
                ]);
                $ret['data']['data']['size'] = $size;
                $ret['data']['data']['md5'] = $md5;
            }
        }
        return $ret;
    }

    /**
     * 上传参数调试文本：标量截断输出，非标量只给类型，便于定位是哪个客户端传了非法值
     * @param mixed $value
     * @return string
     */
    private static function uploadParamDebugText($value)
    {
        if (!is_scalar($value)) {
            return gettype($value);
        }
        $text = $value . '';
        if (function_exists('mb_substr') && mb_strlen($text, 'UTF-8') > 32) {
            return mb_substr($text, 0, 32, 'UTF-8') . '...';
        }
        if (strlen($text) > 32) {
            return substr($text, 0, 32) . '...';
        }
        return $text;
    }

    /**
     * 上传文件到 data_temp
     * @param $category string
     * @param $filename string
     * @param $content string
     * @param $option array|null
     * @param $param array
     * @return array
     */
    public static function uploadToTemp($category, $filename, $content, $option = null, $param = [])
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        if (!isset($param['eventOpt'])) {
            $param['eventOpt'] = [];
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        if (empty(self::$config[$category])) {
            return Response::generate(-1, 'Unknown category : ' . $category);
        }
        $config = self::$config[$category];
        if (empty($filename)) {
            return Response::generate(-2, 'Filename empty');
        }
        if (strlen($filename) > $storage->repository()->maxFilenameByte()) {
            return Response::generate(-3, 'Filename too long ( max 200 bytes )');
        }
        $extension = FileUtil::extension($filename);
        if (!in_array($extension, $config['extensions'])) {
            return Response::generate(-4, L('File extension %s not permit', $extension));
        }
        $deny = self::activeContentDenyMessage($extension, $param);
        if (null !== $deny) {
            return Response::generate(-4, $deny);
        }
        $content = self::sanitizeDataContent($extension, $content);
        $size = strlen($content);
        if ($size == 0) {
            return Response::generate(-5, 'File content empty');
        }
        if ($size > $config['maxSize']) {
            return Response::generate(-5, L('File Size Limit %s', FileUtil::formatByte($config['maxSize'])));
        }
        $updateTimestamp = time();
        $retry = 0;
        do {
            $path = strtolower(Str::random(32)) . '.' . $extension;
            $fullPath = AbstractDataStorage::DATA_TEMP . '/' . $category . '/' . $path;
        } while ($retry++ < 10 && $storage->has($fullPath));
        if ($retry >= 10) {
            return Response::generate(-7, 'Upload fail');
        }
        $storage->put($fullPath, $content);
        DataFileUploadedEvent::fire($storage->driverName(), $category, $fullPath, $param['eventOpt']);
        $dataTemp = $storage->repository()->addTemp($category, $path, $filename, $size);
        $path = config('data.baseUrl', '/') . AbstractDataStorage::DATA_TEMP . '/' . $dataTemp['category'] . '/' . $dataTemp['path'];
        $fullPath = $path;
        if (!empty($option['domain'])) {
            $fullPath = $option['domain'] . $path;
        }
        return Response::generateSuccessData([
            'dataTemp' => $dataTemp,
            'path' => $path,
            'fullPath' => $fullPath,
        ]);
    }

    /**
     * 上传文件内容
     * @param string $category
     * @param string $url
     * @param array|null $option
     * @param array $param
     * @return array [
     *     'data' => [
     *         'id'=>1,
     *     ],
     *     'path' => 'data/image/xxxx.jpg',
     *     'fullPath' => '/data/image/xxx.jpg',
     * ]
     */
    public static function uploadFromUrl($category, $url, $option = null, $param = [])
    {
        $ext = PathUtil::getExtention($url, 'bin');
        $filename = PathUtil::getFilename($url);
        $localPath = FileUtil::savePathToLocalTemp($url, $ext, true);
        if (empty($localPath)) {
            return Response::generate(-1, 'Download file fail');
        }
        $ret = DataManager::upload($category, $filename, file_get_contents($localPath), $option, $param);
        if (Response::isError($ret)) {
            return $ret;
        }
        FileUtil::safeCleanLocalTemp($localPath);
        return $ret;
    }

    /**
     * 按扩展名过滤文件内容（HTML、SVG 存储型 XSS 防护）
     * @param $extension string
     * @param $content string
     * @return string
     */
    public static function sanitizeDataContent($extension, $content)
    {
        $extension = strtolower($extension);
        if (!self::isUploadFilterEnabled($extension)) {
            return $content;
        }
        if ('svg' === $extension) {
            return FileUtil::sanitizeSvg($content);
        }
        if (in_array($extension, ['html', 'htm', 'xhtml', 'xht', 'shtml', 'shtm'])) {
            return self::sanitizeHtmlContent($content);
        }
        return $content;
    }

    /**
     * 过滤上传 HTML 文件内容，移除脚本、事件属性、危险协议及 SVG/iframe 等可执行元素
     *
     * @param string $content
     * @return string
     */
    private static function sanitizeHtmlContent($content)
    {
        return Purifier::cleanHtml($content, [
            'HTML.Allowed' => 'p,br,div,span,a[href|title|target],strong,b,i,em,u,s,ul,ol,li,h1,h2,h3,h4,h5,h6,code,pre,blockquote,img[src|alt|width|height],table,thead,tbody,tr,td[colspan|rowspan],th[colspan|rowspan]',
            'HTML.SafeIframe' => false,
            'AutoFormat.AutoParagraph' => false,
            'CSS.AllowTricky' => false,
            'Attr.AllowedFrameTargets' => ['_blank', '_self'],
            'URI.AllowedSchemes' => [
                'http' => true,
                'https' => true,
                'mailto' => true,
            ],
        ]);
    }

    /**
     * 上传文件内容
     * @param string $category 上传分类，image｜file｜video｜audio
     * @param string $filename 包含后缀名的文件
     * @param string $content 文件内容
     * @param array $option 上传驱动配置
     * @param array $param 其他参数
     * @return array [
     *   'code' => 0,
     *   'msg' => 'ok',
     *   'data' => [
     *     'uploadStatus' => 'success|exists',
     *     'data' => [
     *         'id'=>1,
     *     ],
     *     'path' => 'data/image/xxxx.jpg',
     *     'fullPath' => '/data/image/xxx.jpg',
     *   ]
     * ]
     */
    public static function upload($category, $filename, $content, $option = null, $param = [])
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        if (!isset($param['eventOpt'])) {
            $param['eventOpt'] = [];
        }
        if (!isset($param['md5DuplicateIgnore'])) {
            $param['md5DuplicateIgnore'] = false;
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        if (empty(self::$config[$category])) {
            return Response::generate(-1, 'Unknown category : ' . $category);
        }

        $config = self::$config[$category];
        if (empty($filename)) {
            return Response::generate(-2, 'Filename empty');
        }
        if (strlen($filename) > $storage->repository()->maxFilenameByte()) {
            return Response::generate(-3, 'Filename too long ( max 200 bytes )');
        }
        $extension = FileUtil::extension($filename);
        if (!in_array($extension, $config['extensions'])) {
            return Response::generate(-4, L('File extension %s not permit', $extension));
        }
        $deny = self::activeContentDenyMessage($extension, $param);
        if (null !== $deny) {
            return Response::generate(-4, $deny);
        }
        $content = self::sanitizeDataContent($extension, $content);
        $size = strlen($content);
        if ($size == 0) {
            return Response::generate(-5, 'File content empty');
        }
        if ($size > $config['maxSize']) {
            return Response::generate(-5, L('File Size Limit %s', FileUtil::formatByte($config['maxSize'])));
        }

        $md5 = md5($content);

        if ($param['md5DuplicateIgnore']) {
            $data = $storage->repository()->getDataBy([
                'md5' => $md5,
                'category' => $category,
                'size' => $size,
            ]);
            if ($data) {
                return Response::generateSuccessData([
                    'uploadStatus' => 'exists',
                    'data' => $data,
                    'path' => config('data.baseUrl', '/') . AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'],
                    'fullPath' => self::fixDataFull($data, $option),
                ]);
            }
        }

        $updateTimestamp = time();
        $retry = 0;
        do {
            $path = date('Y/m/d/', $updateTimestamp) . (time() % 86400) . '_' . strtolower(Str::random(4)) . '_' . mt_rand(1000, 9999) . '.' . $extension;
            $fullPath = AbstractDataStorage::DATA . '/' . $category . '/' . $path;
        } while ($retry++ < 10 && $storage->has($fullPath));
        if ($retry >= 10) {
            return Response::generate(-7, 'Upload fail');
        }
        $storage->put($fullPath, $content);
        DataFileUploadedEvent::fire($storage->driverName(), $category, $fullPath, $param['eventOpt']);
        $data = $storage->repository()->addData($category, $path, $filename, $size, $md5);
        $data = $storage->updateDriverDomain($data);
        $path = config('data.baseUrl', '/') . AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        $fullPath = $path;
        if (!empty($data['domain'])) {
            $fullPath = $data['domain'] . $path;
        } else {
            $fullPath = self::fixFull($fullPath);
        }
        return Response::generateSuccessData([
            'uploadStatus' => 'success',
            'data' => $data,
            'path' => $path,
            'fullPath' => $fullPath,
        ]);
    }

    /**
     * 根据TempData完整路径存储
     * @param $dataTempFullPath string
     * @param $option null
     * @return array
     * @throws \Exception
     */
    public static function storeTempDataByPath($dataTempFullPath, $option = null, $param = [])
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $dataTempFullPath = trim($dataTempFullPath, '/');
        if (preg_match(AbstractDataStorage::PATTERN_DATA_TEMP, $dataTempFullPath, $mat)) {
            return self::storeTempData($mat[1], $mat[2], $option, $param);
        }
        return Response::generate(-1, 'TempPath Invalid', null);
    }

    /**
     * 根据Category和TempData路径存储
     * @param $category
     * @param $tempPath
     * @param null $option
     * @return array
     * @throws \Exception
     */
    public static function storeTempData($category, $dataTempPath, $option = null, $param = [])
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $dataTemp = $storage->repository()->getTemp($category, $dataTempPath);
        if (empty($dataTemp)) {
            return Response::generate(-1, L('TempPathNotExists'));
        }
        $extension = FileUtil::extension($dataTemp['filename']);
        $deny = self::activeContentDenyMessage($extension, $param);
        if (null !== $deny) {
            // 清理已存在的临时文件，避免活动内容残留在 data_temp 目录
            try {
                $storage->delete(AbstractDataStorage::DATA_TEMP . '/' . $dataTemp['category'] . '/' . $dataTemp['path']);
            } catch (\Exception $e) {
            }
            $storage->repository()->deleteTempById($dataTemp['id']);
            return Response::generate(-4, $deny);
        }
        $updateTimestamp = time();
        $path = date('Y/m/d/', $updateTimestamp) . (time() % 86400) . '_' . strtolower(Str::random(4)) . '_' . mt_rand(1000, 9999) . '.' . $extension;
        $fullPath = AbstractDataStorage::DATA . '/' . $category . '/' . $path;

        $from = AbstractDataStorage::DATA_TEMP . '/' . $dataTemp['category'] . '/' . $dataTemp['path'];
        $to = AbstractDataStorage::DATA . '/' . $dataTemp['category'] . '/' . $path;

        if (!$storage->has($from)) {
            $storage->repository()->deleteTempById($dataTemp['id']);
            return Response::generate(-3, L('TempPathNotExists'));
        }

        // 临时文件转正式存储前过滤内容，并同步过滤后的实际大小与 md5
        if (self::isUploadFilterEnabled($extension)) {
            $rawContent = $storage->get($from);
            if (null !== $rawContent && false !== $rawContent) {
                $cleanContent = self::sanitizeDataContent($extension, $rawContent);
                if ($cleanContent !== $rawContent) {
                    $storage->put($from, $cleanContent);
                    $rawContent = $cleanContent;
                }
                $actualSize = strlen($rawContent);
                $actualMd5 = md5($rawContent);
                if ($dataTemp['size'] != $actualSize || $dataTemp['md5'] != $actualMd5) {
                    $dataTemp['size'] = $actualSize;
                    $dataTemp['md5'] = $actualMd5;
                }
            }
        }

        $storage->move($from, $to);
        $data = $storage->repository()->addData($dataTemp['category'], $path, $dataTemp['filename'], $dataTemp['size'], $dataTemp['md5']);
        $data = $storage->updateDriverDomain($data);
        $storage->repository()->deleteTempById($dataTemp['id']);
        $path = config('data.baseUrl', '/') . AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        $fullPath = $path;
        if (!empty($data['domain'])) {
            $fullPath = $data['domain'] . $path;
        } else {
            $fullPath = self::fixFull($fullPath);
        }
        return Response::generate(0, 'ok', [
            'data' => $data,
            'path' => $path,
            'fullPath' => $fullPath,
        ]);
    }

    /**
     * 根据ID删除文件（包括物理软删除）
     * @param $id
     * @param $option
     */
    public static function deleteById($id, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $data = $storage->repository()->getDataById($id);
        if (empty($data)) {
            return null;
        }
        if ($storage->driverName() != $data['driver']) {
            $driver = DataStorageType::toDriverName($data['driver']);
            $option = self::prepareOption(['driver' => $driver]);
            $storage = self::storage($option);
        }
        $file = AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        if ($storage->has($file)) {
            $storage->softDelete($file);
        }
        $storage->repository()->deleteDataById($id);
        DataDeletedEvent::fire($data);
        return $data;
    }

    /**
     * 根据路径删除
     *
     * @param $path string
     * @throws \Exception
     * @example path
     * /data/image/2025/03/03/6207_ohau_8710.wav
     * http://example.com/data/image/2025/03/03/6207_ohau_8710.wav
     * http://example.com/data/image/2025/03/03/6207_ohau_8710.wav?foo=bar
     */
    public static function deleteByPath($path)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $data = $storage->repository()->getDataByPath($path);
        if (empty($data)) {
            return null;
        }
        if ($storage->driverName() != $data['driver']) {
            $driver = DataStorageType::toDriverName($data['driver']);
            $option = self::prepareOption(['driver' => $driver]);
            $storage = self::storage($option);
        }
        $file = AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        if ($storage->has($file)) {
            $storage->softDelete($file);
        }
        $storage->repository()->deleteDataById($data['id']);
        DataDeletedEvent::fire($data);
        return $data;
    }

    /**
     * 根据路径查找数据
     *
     * @param $path
     * @param null $option
     * @throws \Exception
     */
    public static function getByPath($path, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $data = $storage->repository()->getDataByPath($path);
        if (empty($data)) {
            return Response::generateError('Data Not Found');
        }
        $path = AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        return Response::generateSuccessData([
            'path' => $path,
            'data' => $data,
            'fullPath' => self::fixDataFull($data),
        ]);
    }

    public static function getById($id, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $data = $storage->repository()->getDataById($id);
        if (empty($data)) {
            return Response::generateError('Data Not Found');
        }
        $path = AbstractDataStorage::DATA . '/' . $data['category'] . '/' . $data['path'];
        return Response::generateSuccessData([
            'path' => $path,
            'data' => $data,
            'fullPath' => self::fixDataFull($data),
        ]);
    }

    /**
     * 根据路径删除DataTemp
     *
     * @param $tempDataPath
     * @param null $option
     * @throws \Exception
     */
    public static function deleteDataTempByPath($tempDataPath, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $dataTemp = $storage->repository()->getTempByPath($tempDataPath);
        if (empty($dataTemp)) return;
        try {
            $storage->delete($tempDataPath);
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            $ignores = [
                'File not found at path'
            ];
            $found = false;
            foreach ($ignores as $ignore) {
                if (strstr($msg, $ignore)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw $e;
            }
        }
        $storage->repository()->deleteTempById($dataTemp['id']);
    }


    /**
     * 解析已上传文件路径
     *
     * @param $url string 文件路径 /data/xxxxxxx.xxx http://xxx.com/data/xxxxxxx.xxx
     * @return array
     */
    public static function parseDataUrl($url)
    {
        if (preg_match(AbstractDataStorage::PATTERN_DATA_STRING, $url, $mat)) {
            return Response::generateSuccessData([
                'url' => $mat[0],
                'category' => $mat[1],
                'path' => $mat[2],
            ]);
        }
        return Response::generateError('parse error');
    }

    /**
     * 准备文件到本地可用
     * @param $path string 文件路径 /data/xxxxxxx.xxx data_temp/xxxxxx.xxx /data_temp/xxxxxxx.xxx http://www.example.com/data/xxxxx.xxx
     * @param $option
     * @return array
     */
    public static function preparePathForLocal($path, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $fileFullPath = $storage->getDriverFullPath($path);
        $localFile = FileUtil::savePathToLocalTemp($fileFullPath, '.' . FileUtil::extension($path));
        if (!file_exists($localFile)) {
            return Response::generate(-1, L('SaveFileError') . ' - ' . $path);
        }
        $base = public_path('');
        return Response::generate(0, null, [
            'path' => $localFile,
            'baseUrl' => ltrim(str_replace('\\', '/', substr($localFile, strlen($base))), '/\\'),
            'name' => basename($localFile),
        ]);
    }


    /**
     * 准备文件到本地可用（使用内网域名）
     * @param $path string 文件路径 /data/xxxxxxx.xxx /data_temp/xxxxxxx.xxx http://www.example.com/data/xxxxx.xxx
     * @param $option
     * @return array
     * @throws
     * @deprecated delete at 2024-04-25 使用 preparePathForLocal 即可
     */
    public static function preparePathInternalForLocal($path, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $fileFullPath = $storage->getDriverFullPathInternal($path);
        $localFile = FileUtil::savePathToLocalTemp($fileFullPath, '.' . FileUtil::extension($path));
        if (!file_exists($localFile)) {
            return Response::generate(-1, L('SaveFileError') . ' - ' . $path);
        }
        $base = public_path('');
        return Response::generate(0, null, [
            'path' => $localFile,
            'baseUrl' => ltrim(str_replace('\\', '/', substr($localFile, strlen($base))), '/\\'),
            'name' => basename($localFile),
        ]);
    }

    public static function getDataTempFileContent($tempDataPath, $option = null)
    {
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        $fileFullPath = $storage->getDriverFullPath($tempDataPath);
        $localFile = FileUtil::savePathToLocalTemp($fileFullPath, '.' . FileUtil::extension($tempDataPath));
        if (!file_exists($localFile)) {
            return null;
        }
        $content = file_get_contents($localFile);
        @unlink($localFile);
        return $content;
    }

    public static function isDataTemp($path)
    {
        return preg_match(AbstractDataStorage::PATTERN_DATA_TEMP, $path);
    }

    public static function fix($path, $option = null)
    {
        if (Str::startsWith($path, 'http://') || Str::startsWith($path, 'https://') || Str::startsWith($path, '//')) {
            return $path;
        }
        if (Str::startsWith($path, '/')) {
            $path = substr($path, 1);
        }
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        return AssetsUtil::fix($storage->getDriverFullPath($path), false);
    }

    public static function fixFull($path, $option = null)
    {
        if (Str::startsWith($path, 'http://') || Str::startsWith($path, 'https://') || Str::startsWith($path, '//')) {
            return $path;
        }
        if (Str::startsWith($path, '/')) {
            $path = substr($path, 1);
        }
        if (empty($option)) {
            $option = self::getConfigOption();
        }
        $option = self::prepareOption($option);
        $storage = self::storage($option);
        return AssetsUtil::fixFull($storage->getDriverFullPath($path), false);
    }

    public static function fixDataFull($data, $option = null)
    {
        $path = join('/', [
            AbstractDataStorage::DATA,
            $data['category'],
            $data['path'],
        ]);
        $fullPath = $path;
        if (!empty($data['domain'])) {
            $fullPath = $data['domain'] . '/' . $path;
        } else {
            $fullPath = self::fixFull($fullPath);
        }
        return $fullPath;
    }

    public static function mergeData(&$list, $key = 'dataId', $mergeDataKey = '_data')
    {
        if (empty($list)) {
            return;
        }
        $dataIds = ArrayUtil::flatItemsByKey($list, $key);
        if (empty($dataIds)) {
            return;
        }
        $data = Data::whereIn('id', $dataIds)->get()->toArray();
        $dataMap = ArrayUtil::mapItemsByKey($data, 'id');
        foreach ($list as &$item) {
            $dataId = $item[$key];
            if (isset($dataMap[$dataId])) {
                $item[$mergeDataKey] = $dataMap[$dataId];
            } else {
                $item[$mergeDataKey] = null;
            }
        }
    }

    public static function mergeDataUrl(&$list, $key = 'dataId', $mergeDataKey = '_dataUrl')
    {
        if (empty($list)) {
            return;
        }
        self::mergeData($list, $key, $mergeDataKey);
        foreach ($list as &$item) {
            if (empty($item[$mergeDataKey])) {
                continue;
            }
            $item[$mergeDataKey] = self::fixDataFull($item[$mergeDataKey]);
        }
    }

}
