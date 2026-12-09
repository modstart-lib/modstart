<?php


namespace ModStart\Admin\Controller;


use Illuminate\Routing\Controller;
use ModStart\Admin\Auth\Admin;
use ModStart\Admin\Auth\AdminPermission;
use ModStart\Core\Input\Request;
use ModStart\Core\Input\Response;
use ModStart\Data\DataManager;
use ModStart\Data\DataStorageType;
use ModStart\Data\FileManager;
use ModStart\Data\UeditorManager;
use ModStart\Data\UploadAllowType;

class DataController extends Controller
{
    public function fileManager($category, $storageTypeConfig = null)
    {
        if (Request::isPost()) {
            $option = [];
            if ($storageTypeConfig) {
                $storageType = modstart_config($storageTypeConfig, '');
                if ($storageType) {
                    $option['driver'] = DataStorageType::toDriverName($storageType);
                }
            }
            return FileManager::handle(
                $category,
                'admin_upload', 'admin_upload_category',
                Admin::id(),
                null,
                function ($action) {
                    switch ($action) {
                        case 'config':
                            break;
                        case 'categoryDelete':
                        case 'fileDelete':
                            AdminPermission::demoCheck();
                            AdminPermission::permitCheck('DataFileManagerDelete');
                            break;
                        case 'init':
                        case 'upload':
                        case 'uploadEnd':
                        case 'save':
                        case 'saveRaw':
                        case 'uploadAndSaveBase64':
                        case 'uploadDirect':
                        case 'uploadDirectRaw':
                            AdminPermission::demoCheck();
                            AdminPermission::permitCheck('DataFileManagerUpload');
                            break;
                        case 'fileEdit':
                        case 'categoryEdit':
                            AdminPermission::demoCheck();
                            AdminPermission::permitCheck('DataFileManagerAdd/Edit');
                            break;
                        case 'list':
                        case 'category':
                            AdminPermission::permitCheck('DataFileManagerView');
                            break;
                        default:
                            Response::quit(-1, 'Data Permit Denied');
                            break;
                    }
                },
                [
                    // 后台管理员属于可信上传通道：显式放行活动内容（html/css 等），与可编辑模板的权限等价；
                    // 会员端 / 客服 / 工具箱等前台入口不声明 allows，默认被 DataManager 拦截
                    'allows' => [UploadAllowType::ACTIVE_CONTENT],
                    'eventOpt' => [
                        'param' => array_merge([
                            'userType' => 'admin',
                            'userId' => Admin::id(),
                        ], DataManager::uploadChannelParam())
                    ]
                ]
            );
        }
        FileManager::prepareLang();
        return view('modstart::admin.data.fileManager', [
            'category' => $category,
            'pageTitle' => L('Select' . ucfirst($category)),
        ]);
    }

    public function ueditor()
    {
        return UeditorManager::handle('admin_upload', 'admin_upload_category', Admin::id(), null, [
            'eventOpt' => [
                'param' => [
                    'userType' => 'admin',
                    'userId' => Admin::id(),
                ]
            ]
        ]);
    }
}
