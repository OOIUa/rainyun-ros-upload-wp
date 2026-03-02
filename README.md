# 雨云对象存储上传插件

[![WordPress](https://img.shields.io/badge/WordPress-5.0%2B-blue.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-GPL%20v2-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

一个简洁高效的 WordPress 插件，自动将媒体库图片上传到雨云对象存储(ROS)，支持 S3 协议。

## 功能特点

- 自动同步 - 上传图片时自动同步到对象存储
- S3 兼容 - 基于标准 S3 签名 v4，无需额外 SDK
- 文件重命名 - 支持随机、日期、哈希、序号等命名规则
- 自定义路径 - 支持自定义上传文件夹，支持变量替换
- CDN 加速 - 支持自定义访问域名
- 缩略图同步 - 自动上传所有尺寸缩略图
- 自动清理 - 可选上传成功后删除本地文件
- 调试模式 - 内置调试日志，方便排查问题

## 安装方法

### 方法一：手动安装（推荐）

1. 下载插件文件 `rainyun-ros-uploader.php`
2. 在 WordPress 插件目录创建文件夹：
   ```
   /wp-content/plugins/rainyun-ros-uploader/
   ```
3. 将文件上传到该目录
4. 进入 WordPress 后台 → 插件 → 激活插件

### 方法二：ZIP 上传

1. 创建包含插件文件的 ZIP 压缩包
2. 进入 WordPress 后台 → 插件 → 安装插件 → 上传插件
3. 选择 ZIP 文件并安装
4. 激活插件

## 配置说明

### 1. 获取雨云对象存储信息

登录 [雨云控制台](https://www.rainyun.com/)，进入对象存储管理：

- **Endpoint** - API 地址，如 `https://cn-sy1.rains3.com`
- **Access Key** - 访问密钥
- **Secret Key** - 密钥
- **Bucket** - 存储桶名称

### 2. 插件设置

进入 WordPress 后台 → 设置 → 雨云对象存储：

| 设置项 | 说明 |
|--------|------|
| Endpoint 地址 | 对象存储 API 地址 |
| Access Key | 访问密钥 |
| Secret Key | 密钥 |
| 存储桶名称 | Bucket 名称 |
| 访问 URL 前缀 | CDN 域名（可选） |
| 自动上传 | 启用后自动同步图片 |
| 删除本地文件 | 上传成功后删除本地副本 |
| 文件重命名 | 选择命名规则 |
| 自定义文件夹 | 自定义存储路径 |

### 3. 文件重命名规则

| 规则 | 示例 | 说明 |
|------|------|------|
| 保持原文件名 | `image.png` | 自动转换非 ASCII 字符 |
| 随机字符串 | `a1b2c3d4e5f6.png` | 12位随机字符 |
| 日期时间 | `20260302193045.png` | 时间戳格式 |
| 文件哈希 | `d41d8cd98f00.png` | 基于文件内容 |
| 序号 | `00001.png` | 自增序号 |

### 4. 自定义文件夹变量

支持以下变量替换：

| 变量 | 示例值 |
|------|--------|
| `{year}` | 2026 |
| `{month}` | 03 |
| `{day}` | 02 |

示例配置：
- `images` → `images/a1b2c3d4.png`
- `uploads/{year}/{month}` → `uploads/2026/03/a1b2c3d4.png`

## 使用方法

### 自动上传

1. 启用"自动上传"选项
2. 正常上传图片到 WordPress 媒体库
3. 插件自动将图片同步到对象存储

### 手动测试

1. 完成配置后点击"测试连接"
2. 查看调试日志确认上传状态

## 常见问题

### 上传失败：签名错误

**原因**：密钥错误或时间不同步

**解决**：
1. 检查 Access Key 和 Secret Key 是否正确
2. 确保服务器时间准确

### 图片显示 404

**原因**：访问权限或 URL 配置问题

**解决**：
1. 检查存储桶权限设置
2. 确认 URL 前缀配置正确
3. 开启调试日志查看实际上传路径

### 中文文件名乱码

**原因**：URL 编码问题

**解决**：
1. 开启文件重命名功能
2. 选择"随机字符串"或"日期时间"规则

### 缩略图未上传

**原因**：钩子未正常触发

**解决**：
1. 检查插件是否正确激活
2. 查看调试日志中的钩子状态
3. 确认 WordPress 版本兼容性

## 技术特性

- **纯 PHP 实现** - 无需 Composer，无需 AWS SDK
- **S3 签名 v4** - 标准兼容，安全可靠
- **WordPress 原生** - 使用 WordPress HTTP API，兼容性好
- **轻量级** - 单文件插件，无额外依赖

## 文件结构

```
rainyun-ros-uploader/
├── rainyun-ros-uploader.php    # 主插件文件
└── README.md                    # 说明文档
```

## 系统要求

- WordPress 5.0+
- PHP 7.4+
- PHP 扩展：curl, hash, json

## 更新日志

### v1.0.3
- 新增版权和推广区域
- 优化设置页面 UI
- 添加调试日志开关

### v1.0.2
- 新增文件重命名功能
- 新增自定义文件夹功能
- 优化 S3 签名兼容性
- 修复中文文件名上传问题

### v1.0.1
- 新增调试日志功能
- 新增测试连接功能
- 优化上传流程

### v1.0.0
- 初始版本发布
- 支持自动上传到对象存储
- 支持 S3 协议

## 贡献指南

欢迎提交 Issue 和 Pull Request！

1. Fork 本仓库
2. 创建功能分支 (`git checkout -b feature/AmazingFeature`)
3. 提交更改 (`git commit -m 'Add some AmazingFeature'`)
4. 推送到分支 (`git push origin feature/AmazingFeature`)
5. 提交 Pull Request

## 许可证

本项目基于 GPL v2 许可证开源 - 详见 [LICENSE](https://www.gnu.org/licenses/gpl-2.0.html) 文件

## 相关链接

- [雨云官网](https://www.rainyun.com/)
- [雨云对象存储文档](https://www.rainyun.com/docs/ros)
- [WordPress 插件开发文档](https://developer.wordpress.org/plugins/)

## 支持作者

如果这个插件对你有帮助，欢迎：

- Star 本仓库
- 提交反馈和建议
- 推荐给更多人使用

---

Made with by Your Name
