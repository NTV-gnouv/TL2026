# Triển khai TL2026 trên cPanel

Dùng một thư mục clone riêng ngoài khu vực public. Gắn document root của tên miền hoặc tên miền phụ cho game vào `backend/public` trong clone. Backend yêu cầu PHP 8.2 hoặc mới hơn với PDO MySQL và mbstring. Apache cần cho phép rewrite qua `.htaccess`. Cấu hình trò chơi phải ở ngoài document root.

## Cơ sở dữ liệu

Tạo database rỗng trong cPanel và gán quyền cho tài khoản import. Từ máy có dữ liệu JSON đã trích xuất, tạo bộ SQL khởi tạo riêng:

```bash
umask 077
database/thoiloan/export-host-schema > .local/thoiloan-host-seed.sql
```

Import tệp vào đúng database cPanel đã tạo, chọn database đó trước khi import. Tệp không tạo database, tài khoản chơi hay sao chép dữ liệu làng trên máy phát triển. Tệp chỉ gồm cấu trúc và danh mục cần để chạy server. Giữ tệp xuất trong vùng riêng.

Tạo tệp `.local/hosting.php` trong clone trên host hoặc đặt đường dẫn tuyệt đối bằng biến `THOILOAN_CONFIG`. Giới hạn quyền đọc của tệp theo user PHP:

```php
<?php
return [
    'dsn' => 'mysql:host=localhost;dbname=CPANEL_DATABASE;charset=utf8mb4',
    'user' => 'CPANEL_DB_USER',
    'password' => 'SET_THIS_ON_THE_HOST',
];
```

Bật HTTPS trên tên miền đã gắn và thử `/api/health`. API khỏe trả `{"status":"ok"}`. Sau đó dùng một tài khoản thử để kiểm tra đăng ký, hiển thị làng và tải lại.

## Đồng bộ từ GitHub

Tạo checkout nhánh `main` của repo GitHub bằng tài khoản hosting. Sau khi xác nhận document root và database, chạy `deploy/sync` trong clone để kiểm tra lấy bản cập nhật. Đặt cron chạy script bằng đường dẫn tuyệt đối, ví dụ mỗi 5 phút. Script chỉ fast-forward từ `origin/main`, bỏ qua lượt chạy nếu một lượt đồng bộ khác đang giữ khóa, và từ chối đồng bộ khi có chỉnh sửa cục bộ trên file theo dõi.

Cron chỉ đồng bộ mã ứng dụng. Thay đổi schema cần import migration đã kiểm tra trước khi cập nhật bản chạy. Cấu hình riêng trong `.local` vẫn nằm ngoài document root và Git.

Tài liệu cPanel về [triển khai Git bằng cron](https://docs.cpanel.net/knowledge-base/web-services/guide-to-git-set-up-deployment-cron-jobs/).

### Khi tên miền dùng một document root cố định

Giữ checkout ngoài document root. Chạy `deploy/host-sync /duong-dan/document-root` trên host thay cho `deploy/sync`. Script cập nhật checkout từ nhánh main và xuất các tệp công khai cùng bộ định tuyến vào document root. Các tệp kết nối và schema ở ngoài web root. Khi cài cron, dùng chính lệnh này với hai đường dẫn tuyệt đối.

Phiên bản đang phục vụ được trả trong trường `revision` của `GET /api/health`. Host ghi thời điểm UTC và commit của mỗi lần xuất bản mới vào `.local/publish.log`.
