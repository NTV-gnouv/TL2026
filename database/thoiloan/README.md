# Database Thời Loạn · Bước 1

`thoiloan_server` là database mới cho phần xây làng, kinh tế, huấn luyện và chiến đấu. Phiên MariaDB dùng binary của XAMPP và socket riêng trong workspace. Các tệp của bản demo và database cũ `thoiloan_new` nằm ngoài phạm vi schema này.

## Cài đặt

Chạy từ thư mục gốc dự án:

```bash
database/thoiloan/install
```

Script tạo database nếu cần, nhập danh mục từ `recovered/apk/assets/json` và dùng khóa danh mục để cập nhật khi nhập lại. Script đọc các file JSON gốc tại chỗ. Danh mục nhập được 485 cấp công trình, 228 cấp quân, 45 cấp phép và 27 chướng ngại. Có 58 tài liệu cấu hình trong `catalog_rules`. Bộ nhập dùng danh sách tệp gameplay xác định trước. Cấu hình tài khoản dịch vụ, phân tích và thanh toán của client cũ nằm ngoài danh sách.

Nếu dùng MariaDB chính của XAMPP, chỉ định socket và tài khoản quản trị của dịch vụ đó:

```bash
THOILOAN_DB_SOCKET=/opt/lampp/var/mysql/mysql.sock \
  THOILOAN_DB_ADMIN=root database/thoiloan/install --password
```

Truy cập bản cục bộ:

```bash
/opt/lampp/bin/mysql --no-defaults --socket="$PWD/.local/mariadb/mysql.sock" thoiloan_server
```

## Mô hình dữ liệu

| Bảng | Vai trò |
| --- | --- |
| `catalog_entries`, `catalog_rules` | Mã và cấp đối tượng, thông số nguồn, giới hạn, bảng chiến dịch và bảng luật tham khảo |
| `accounts`, `bases` | Tài khoản, làng, kích thước bản đồ, Vàng, Dầu, Dầu đen, G và Cúp |
| `base_objects`, `base_tiles` | Công trình, vật cản và ô bị chiếm. Khóa theo làng và tọa độ ngăn hai đối tượng chiếm cùng một ô |
| `builders`, `builder_jobs` | Tối đa năm thợ theo làng. Mỗi thợ và công trình tối đa một việc đang chờ |
| `production_jobs`, `army_inventory`, `research_levels` | Hàng huấn luyện, chế phép, nghiên cứu và số lượng quân/phép sẵn có |
| `battles`, `battle_commands` | Bản chụp bản đồ phòng thủ, phiên bản mô phỏng, chuỗi thao tác, tỷ lệ phá hủy, sao, chiến lợi phẩm và thay đổi Cúp |
| `resource_ledger` | Biến động tài nguyên theo mã thao tác. Khóa duy nhất ngăn ghi lại cùng biến động cho cùng loại tài nguyên |

Số thứ tự mua Nhà Thợ Xây được giữ trong rule `BuilderHut`. Danh mục công trình có một cấp `BDH_1` và người chơi có tối đa năm ô thợ. Tỷ lệ phá hủy dùng điểm cơ bản. Ví dụ 5.000 tương ứng 50%.

## Tiến trình, bang và sự kiện

`progression.sql` bổ sung 17 bảng:

| Nhóm | Dữ liệu |
| --- | --- |
| Làng khởi đầu | `starter_templates`, `starter_objects`. Mẫu `apk_7_6_12` giữ nguyên số dư và tọa độ trong `InitGame.json`, gồm một thợ, năm công trình và 57 chướng ngại |
| Chiến dịch | `campaign_stages`, `campaign_progress`. Đã nhập 50 màn và đội quân thử cho 10 màn có cấu hình. Cột `defense_layout` để trống tới khi xác minh được bố cục phòng thủ |
| Chiến đấu | `battle_setup`, `base_protection`. Lưu đội hình xuất quân, phiên bản luật, seed tùy engine và thời hạn bảo vệ căn cứ |
| Bang hội | `clans`, `clan_members`, ba bảng yêu cầu/gửi/tồn quân viện và ba bảng lịch bang chiến/danh sách tham gia/lượt đánh |
| Nhiệm vụ và vật phẩm | `event_runs`, `player_objectives`, `player_items`. Lưu lịch triển khai mới, bản chụp luật, tiến độ, thời điểm nhận và vật phẩm có thể hết hạn |

Mẫu làng chọn lưới 42×42 theo kích thước TMX trong APK. Hai chướng ngại trong `InitGame.json` chiếm tới cột x=40, nên lưới 40×40 đánh chỉ số từ 0 không chứa đủ. Bộ nhập kiểm tra cả 376 ô của mẫu nằm trong lưới và không chồng nhau. Đây là quy ước lưu dữ liệu cho server mới. Khi tạo làng từ mẫu này, API cần lấy kích thước từ template thay cho mặc định của bảng `bases`.

Các tệp lịch sự kiện lịch sử chỉ được lưu làm cấu hình tham khảo. Cần tạo đợt chạy mới với thời gian và luật đã duyệt trước khi kích hoạt.

## Hợp đồng cho bước backend

- Xây, nâng cấp hoặc di chuyển dùng một giao dịch để kiểm tra vùng đặt theo kích thước bản đồ, ghi toàn bộ ô của đối tượng, cập nhật tài nguyên và đặt việc cho thợ. Khi còn việc xây lần đầu, backend đọc việc đang chờ để xác định công trình chưa thể hoạt động.
- Huấn luyện và nghiên cứu dùng đồng hồ máy chủ. Backend kiểm tra đúng loại cơ sở, hàng đợi, nguyên liệu và sức chứa trước khi ghi.
- Khi bắt đầu trận, backend lưu bản chụp phòng thủ độc lập với bố cục đang sửa của đối phương. Chỉ backend chốt kết quả, cộng thưởng và ghi sổ tài nguyên trong cùng giao dịch.
- Backend cần kiểm tra chung bang, sức chứa viện binh, bên tham chiến đối nghịch và giới hạn lượt đánh khi chốt giao dịch. Luật ghép trận, chiến lợi phẩm, xử hòa, điều kiện mở màn và phần thưởng cần được triển khai theo từng chế độ. Các bảng hiện tại cung cấp nơi lưu trạng thái.

## Kiểm tra trên MariaDB 10.4.32

Đã cài và chạy lại bộ nhập. Đã thử tạo tài khoản và làng, thêm công trình, đặt lịch nâng cấp, xếp hàng huấn luyện, lưu thao tác thả quân, chốt kết quả và ghi biến động vàng. Các thao tác thử nằm trong giao dịch đã rollback. MariaDB từ chối ô thợ thứ sáu. Sau khi mở rộng, đã thử tạo làng từ mẫu, chiếm đủ 376 ô, lưu tiến độ PvE, tạo yêu cầu viện binh và ghi bang chiến, nhiệm vụ, vật phẩm trong giao dịch rồi rollback.
