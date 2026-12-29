# Backend Thời Loạn · Tài khoản, làng và xây dựng

Cổng tài khoản cục bộ mở tại [http://127.0.0.1:8787/](http://127.0.0.1:8787/). Người chơi có thể tự đăng ký bằng tên tài khoản và mật khẩu, rồi xem làng đã nhận. Cổng hiển thị thông tin làng, tài nguyên, lưới tọa độ và trạng thái thợ. Từ đó có thể thu mỏ, đặt, di chuyển và nâng cấp các nhóm công trình được hỗ trợ.

## Chạy cục bộ

Từ thư mục gốc dự án, chạy:

```bash
backend/bin/serve
```

Script cài schema, tạo tài khoản MariaDB `thoiloan_api` cho các bảng API cần truy cập, lưu mật khẩu kết nối ngoài public trong `.local/` và chạy PHP trên `127.0.0.1`. Có thể chọn cổng bằng `THOILOAN_PORT`. Để dùng socket XAMPP chính, đặt `THOILOAN_DB_SOCKET`, `THOILOAN_DB_ADMIN` và truyền tùy chọn `--password` nếu tài khoản quản trị yêu cầu.

## API

| Phương thức và đường dẫn | Nội dung |
| --- | --- |
| `GET /api/health` | Kiểm tra kết nối và dữ liệu mẫu làng |
| `POST /api/auth/register` | Nhận JSON `handle`, `password`. Tạo tài khoản, làng và phiên, trả 201 |
| `POST /api/auth/login` | Nhận cùng hai trường. Tạo phiên mới, trả hồ sơ |
| `POST /api/auth/logout` | Nhận JSON `{}`. Xóa phiên hiện tại |
| `GET /api/me` | Hồ sơ tài khoản đang đăng nhập |
| `GET /api/village` | Làng của tài khoản đang đăng nhập, gồm tài nguyên, tọa độ và kích thước đối tượng, thợ xây |
| `GET /api/catalog/map` | Mã, cấp, footprint, chi phí và thời gian của công trình |
| `POST /api/village/action` | Thu mỏ, đặt, di chuyển hoặc nâng cấp. Cần header `Idempotency-Key` |

Phiên dùng cookie HttpOnly trên đường dẫn `/api/`. Nó hết hạn sau bảy ngày hoặc khi đăng xuất. Máy chủ lưu giá trị băm của mã phiên. Giao diện và API phục vụ từ cùng địa chỉ. Phiên bản này chạy cục bộ. Phần xét duyệt và thanh toán sau này có thể tham chiếu `accounts.id`, khóa định danh dùng chung của hồ sơ và làng.

Đăng ký tạo tài khoản và làng trong cùng giao dịch. Mẫu `apk_7_6_12` có lưới 42×42, năm công trình, 57 vật cản, 376 ô đã chiếm và một thợ. Hồ sơ chỉ lấy làng qua danh tính của phiên. Gói APK đã khôi phục nằm riêng trong `recovered/`, còn bản web gọi các endpoint ở trên.

## Kiểm tra đã chạy

- API trên MariaDB thật: đăng ký, hai yêu cầu trùng tên, sai mật khẩu, đăng nhập lại, kiểm tra cookie, đăng xuất và từ chối mã phiên đã thu hồi.
- Tạo đúng đối tượng, tài nguyên, thợ xây và footprint từ mẫu. Hai người chơi nhận hai làng riêng. Tham số account trên URL không đổi làng của phiên.
- Chrome: đăng ký, đọc danh mục, tải lại làng, đăng xuất, đăng nhập lại và kiểm tra giao diện ở chiều rộng 393 px.
- Tài khoản kiểm thử được xóa theo đúng tên sau nghiệm thu.

## Mốc kinh tế và xây dựng

Trong cổng làng, chọn mỏ đã hoàn thành để thu tài nguyên. Chọn ô trống hoặc điền X/Y để đặt công trình. Muốn di chuyển thì chọn một công trình đã hoàn thành rồi chọn điểm đến. Phần chi tiết hiển thị chi phí và thời gian nếu công trình còn cấp nâng.

API hành động nhận một trong các JSON sau:

```json
{"action":"collect","object_id":12}
{"action":"build","code":"BAR_1","x":12,"y":6}
{"action":"move","object_id":12,"x":15,"y":6}
{"action":"upgrade","object_id":12}
```

Client tạo một `Idempotency-Key` cho mỗi thao tác và giữ nguyên mã khi retry cùng payload. Server khóa hàng của làng trong giao dịch, xử lý việc đến hạn, kiểm tra yêu cầu, sau đó ghi tài nguyên, ô chiếm chỗ và kết quả thao tác. Gửi lại cùng mã và payload nhận kết quả đã ghi cùng trạng thái làng hiện tại. Dùng lại mã cho payload khác trả lỗi 409. Hoàn thành xây/nâng cấp được áp dụng khi đọc làng hoặc gửi thao tác sau hạn, kể cả sau khi khởi động lại server.

Các diễn giải cấu hình dùng ở mốc này:

- Năng suất mỏ `productivity` tính theo giờ, tích lũy tới sức chứa mỏ. Thu hoạch bị giới hạn bởi sức chứa kho trống. Phần nguyên vượt kho giữ lại trong mỏ. Giao dịch thu hoặc đổi cấp làm tròn xuống phần lẻ chưa đủ một đơn vị.
- Sức chứa tính từ Nhà Chính và kho đã hoàn thành. Số Dầu đen cấp từ mẫu làng ban đầu có thể lớn hơn sức chứa nếu chưa có kho tương ứng. Số dư đã có vẫn dùng được.
- Công trình dùng giới hạn số lượng trong bảng Nhà Chính, chi phí Vàng/Dầu/Dầu đen và `buildTime`. `TownHallRequire` được đọc theo cấp Nhà Chính hiện tại. Trường `gem` của mỏ Dầu đen, mua thêm thợ, hoàn thành nhanh bằng G và dọn vật cản còn chờ xác minh và triển khai.

Đã kiểm tra trên MariaDB luồng thu mỏ có giới hạn kho, giữ nguyên phần chưa chuyển, gửi lại thao tác xây/thu, di chuyển, cản đặt chồng ô hoặc vượt biên, giới hạn theo cấp Nhà Chính, thợ bận và hoàn tất xây/nâng cấp. Trong bài kiểm tra hoàn tất, thời điểm được đưa về quá khứ trên tài khoản thử để kiểm tra cách API nhận việc đến hạn.

## Mốc huấn luyện, chế phép và nghiên cứu

Cổng làng có mục **Huấn luyện, phép và nghiên cứu**. Làng mới có sẵn Trại quân. Xây Nhà lính rồi chờ công trình hoàn thành để huấn luyện Chiến binh. Chế phép cần Nhà phép, còn nghiên cứu cần Phòng thí nghiệm và loại quân/phép đã mở khóa.

`GET /api/village` trả thêm `production` với cơ sở, lựa chọn hiện khả dụng, sức chứa, chỗ đã dùng, chỗ giữ cho hàng đợi, kho quân/phép, cấp nghiên cứu và việc đang chờ. Gửi các lệnh sau vào `POST /api/village/action`, giữ `Idempotency-Key` khi thử lại cùng lệnh:

```json
{"action":"train","category":"troop","code":"ARM_1","facility_id":7,"quantity":3}
{"action":"brew","category":"spell","code":"SPE_1","facility_id":8,"quantity":1}
{"action":"research","category":"troop","code":"ARM_1","facility_id":9,"quantity":1}
```

- Mỗi nhà lính hoặc nhà phép xử lý hàng FIFO riêng. Một lô giữ chỗ ngay khi được đăng ký và giải phóng phần chỗ giữ khi từng quân hoặc phép vào kho. Sức chứa kho quân lấy từ Trại quân và sức chứa phép lấy từ Nhà phép đã hoàn thành.
- Nhà lính thường mở nhóm `ARM_` có sức chứa và thời gian huấn luyện được cấu hình. Nhà lính dầu đen mở nhóm `DAR_` đủ điều kiện. Phép nhà máy có sức chứa dương và yêu cầu cấp hợp lệ nằm trong phạm vi triển khai. Anh hùng, quân triệu hồi và phép đặc biệt cần luồng riêng.
- Tốc độ, giá huấn luyện lấy từ `Troop2` theo cấp. Chỗ ở và điều kiện mở khóa lấy từ `TroopBase`. Thời gian chế lấy từ `SpellBase`, giá chế và thông số nghiên cứu lấy từ `SpellLevel`. Hàng nhà lính giới hạn bằng sức chứa `queueLength` của cơ sở.
- Có tối đa một nghiên cứu đang chạy mỗi làng. Quân và phép đã có hoặc đang trong hàng giữ cấp đã ghi, còn công việc mới dùng cấp vừa nghiên cứu. Nâng cấp cơ sở sản xuất đợi hàng đợi của cơ sở xử lý hết.
- API đối soát các việc đến hạn khi đọc hoặc thao tác làng. Phần đã hoàn thành được chuyển vào kho và cập nhật/xóa khỏi hàng trong cùng giao dịch. Các hàng đợi và cấp nghiên cứu dùng bảng đã có trong schema, nên không cần migration mới cho mốc này.

Đã thử huấn luyện theo đồng hồ thật và xác nhận FIFO, chuyển từng đơn vị, giới hạn sức chứa, khóa cấp cơ sở và retry không tạo quân trùng. Kiểm tra phép và nghiên cứu dùng cơ sở thử và đưa thời điểm hoàn thành về quá khứ để xác minh đối soát. Các tài khoản thử đã được dọn sau kiểm tra.

## Mốc PvE thời gian thực

Trong cổng làng, bấm **Đến trận PvE → Vào trận**. Có thể chọn **Quân tập trận** ngay hoặc chọn **Quân trong làng** để dùng Chiến binh, Cung thủ và Gã khổng lồ đã huấn luyện. Chọn loại quân rồi bấm vào vùng xanh ngoài phạm vi bảo vệ của công trình. Nút **Kết thúc trận** chốt kết quả hiện tại. Tải lại trang sẽ nối lại trận đang chạy.

**Đồn tiền tiêu** là màn tập trận mới có mã 1001. Quân tập trận và mức thưởng tham chiếu metadata màn 1 trong XAPK. Bố cục, HP phòng thủ và kích thước lưới được đặt riêng để thử backend. 50 màn gốc vẫn giữ nguyên metadata và bố cục phòng thủ chưa xác minh.

| API | Kết quả |
| --- | --- |
| `GET /api/pve` | Màn tập trận, kỷ lục và trạng thái trận mới nhất của phiên đăng nhập |
| `POST /api/pve/action` | Tạo trận, thả một quân hoặc kết thúc. Gửi `Idempotency-Key` để có thể thử lại an toàn |

Ví dụ payload:

```json
{"action":"start","army_mode":"trial"}
{"action":"deploy_troop","battle_id":42,"unit_key":"ARM_1:1","x":9,"y":0}
{"action":"end","battle_id":42}
```

- Mô phỏng bước 250 ms, kéo dài tối đa 120 giây. Server tự gắn thời gian lệnh và mô phỏng lại từ snapshot bản đồ, bộ chỉ số và chuỗi lệnh đã ghi. Ô công trình và tường còn sống chặn di chuyển. Trường tìm đường dùng BFS bốn hướng và quân tự chọn mục tiêu. Gã khổng lồ ưu tiên phòng thủ, tháp thủ tấn công theo tầm. Các thông số bước đi và tầm đánh được quy đổi cho lưới thử.
- Quân tập trận được cấp miễn phí. Với quân trong làng, kho trừ từng quân ngay khi lệnh thả được chấp nhận. Tài nguyên, quân, số sao và kết quả do server tính.
- Phá Nhà Chính và đạt ít nhất 50% mỗi điều kiện cho một sao. Phá 100% cho ba sao. Tường không tính vào tổng số công trình. Trận kết thúc khi phá hết, hết giờ hoặc người chơi bấm kết thúc.
- Trận có ít nhất một sao lần đầu nhận tối đa 500 vàng và 500 dầu, giới hạn theo chỗ trống trong kho lúc chốt. Trong màn thử, phần vượt sức chứa không được giữ để nhận lại. Mốc thời gian chốt, sao, tiến trình và biến động tài nguyên được ghi trong cùng giao dịch. Thắng lại màn không lặp thưởng.
- Boss, bẫy chiến đấu, quân bay, phép trên chiến trường, bản đồ PvE gốc và PvP chưa nằm trong màn thử này.

Đã kiểm thử 20 lượt thả quân trong một trận chạy theo thời gian thật đến ba sao, kiểm tra ô cấm, cách ly tài khoản, gửi trùng lệnh, kết thúc ngay ở mốc 0 ms, hết giờ, trừ quân đã huấn luyện đúng một lần và chốt thưởng theo sức chứa. Kiểm thử các mốc sao bao gồm Nhà Chính riêng, 50% riêng, kết hợp và 100%.

## Mốc PvP, Cúp và bảo vệ căn cứ

Trong cổng làng, mở **Công thành PvP**, huấn luyện Chiến binh, Cung thủ hoặc Gã khổng lồ và bấm **Tìm đối thủ**. Cần một làng của người chơi khác đang đủ điều kiện. Chọn quân và bấm hai dải ô ngoài rìa để thả. Quân trong làng bị trừ khi thả thành công. Tải lại trang nối lại trận. Nhật ký hiển thị cả công lẫn thủ và Bảng Cúp lấy số dư Cúp hiện tại của các làng.

| API | Kết quả |
| --- | --- |
| `GET /api/raid` | Trận công gần nhất, số Cúp, phí tìm, bảo vệ, nhật ký và bảng Cúp |
| `GET /api/raid/replay?battle_id=…` | Phát lại trận công thủ đã chốt cho hai người tham gia, dùng bản đồ và lệnh đã lưu |
| `POST /api/raid/action` | Tìm trận, gửi lệnh thả quân hoặc kết thúc. Cần `Idempotency-Key` |

```json
{"action":"start"}
{"action":"deploy_troop","battle_id":42,"unit_key":"ARM_1:1","x":0,"y":19}
{"action":"end","battle_id":42}
```

- Ghép theo chênh lệch Cúp nhỏ nhất trong các làng hợp lệ. Server bỏ qua chính mình, làng còn khiên/guard và làng đang bị tấn công. Phí vàng từ `FindPrice` chỉ thu khi tìm được trận. Khi mở trận, nếu người tấn công có bảo vệ thì bảo vệ đó kết thúc. Mỗi người có tối đa một trận đang công.
- Bản chụp giữ công trình đã xây xong, tường, vị trí, cấp, HP và chỉ số tháp. Bố cục trong trận giữ nguyên nếu làng thủ thay đổi. Engine dùng bước 250 ms và tối đa 120 giây như màn PvE. Chướng ngại, bẫy và phép chiến trường vẫn nằm ngoài mô phỏng PvP. Viện binh thủ được bổ sung ở mốc bang hội.
- Quy ước bản thử: chiến thắng từ 1 sao. Trần cướp lúc ghép trận là 20% vàng, 20% dầu và 10% dầu đen. Tiền thực chuyển còn bị giới hạn bởi số dư hiện tại của bên thủ và chỗ trống kho bên công. Mỗi phần cướp được được trừ và cộng cho đúng hai làng trong một giao dịch.
- Thắng tăng 24 Cúp cho bên công và trừ tối đa 24 Cúp bên thủ. Thua trừ tối đa 12 Cúp bên công và cộng 12 Cúp cho bên thủ. Số Cúp tối thiểu là 0. Làng thua khi thủ nhận khiên 20 phút từ lúc server chốt. Đây là luật bản thử được quyết định cho server mới.
- Kết thúc trận, tải kết quả hoặc xử lý trận hết giờ đều dùng chung giao dịch chốt. Server khóa hai làng theo thứ tự ID, ghi chiến lợi phẩm, Cúp và khiên rồi đánh dấu trận đã kết thúc. Phí tìm, thả quân và kết quả đều được kiểm tra khi gửi lại. Trận bỏ dở được đối soát khi đọc trạng thái hoặc khi ghép trận tiếp theo.

Đã kiểm tra trên MariaDB và Chrome: tìm mục tiêu gần Cúp, trừ phí đúng một lần, khóa một làng khỏi hai cuộc công đồng thời, giữ bản chụp khi đối thủ sửa làng, chuyển chiến lợi phẩm, cộng/trừ Cúp, chặn ghép vào làng còn khiên, kết thúc trận hết giờ, tải lại trận và nhật ký. Kiểm thử gửi lệnh đồng thời dùng ba tiến trình PHP.

## Mốc bang hội, quân viện và bang chiến

Tải lại cổng làng rồi mở **Bang hội**. Có thể tạo bang mở, bang duyệt đơn hoặc bang đóng. Người chơi gia nhập bang mở trực tiếp. Với bang duyệt đơn, bang chủ hoặc phó bang có thể duyệt hoặc từ chối. Thành viên có thể rời bang, bang chủ được giữ vai trò trong phiên bản này. Mỗi bang tối đa 50 làng và có thể đặt ngưỡng Cúp qua API.

Trong bang, chọn **Xin quân công** hoặc **Xin quân thủ**. Đồng đội chọn yêu cầu của bạn và số quân trong kho của họ. Viện binh hai nhóm dùng chung sức chứa Nhà Bang, lấy từ `ClanCastle`, nhưng được xếp riêng theo mục đích. Gửi quân trừ kho người gửi trong cùng giao dịch. Yêu cầu tự đóng khi kho viện đầy.

- Quân viện công xuất hiện trong lựa chọn quân khi dùng đội quân trong làng. Server chỉ trừ khi thả thành công. Chiến binh, Cung thủ và Gã khổng lồ được hỗ trợ.
- Quân viện thủ nằm trong bản chụp phòng thủ của PvP và bang chiến. Chúng tự xuất quân khi địch vào tầm Nhà Bang, di chuyển và đánh địch. Ở bản thử, quân viện thủ vẫn được giữ làm lực lượng cố định sau trận. Người chơi có thể đóng yêu cầu đang mở. Luồng giải tán quân viện và chuyển quyền bang chủ là phần mở rộng sau.

### Bang chiến

Bang chủ hoặc phó bang chọn **1–5 người mỗi bên** và vào hàng ghép. Hệ thống ghép hai bang có cùng quy mô đội hình. Đội hình ưu tiên bang chủ, phó bang rồi Cúp. Bố cục phòng thủ và quân viện thủ được chụp lúc ghép. Bản thử có 60 giây chuẩn bị và 30 phút đánh. Mỗi thành viên trong đội hình có tối đa 2 lượt, có thể đánh lại cùng một mục tiêu. Không mở trận mới khi thời gian còn lại dưới 120 giây.

Mỗi làng phòng thủ góp kết quả đánh tốt nhất vào tổng của bên tấn công. Máy chủ so tổng sao rồi tổng tỷ lệ phá hủy của các lượt tốt nhất. Nếu hai chỉ số bằng nhau thì hòa. Khi kết thúc, server chốt các lượt chưa kết thúc và cấp thưởng một lần cho thành viên đã thả ít nhất một quân trong bang chiến, theo mức tối đa 300 vàng và dầu mỗi loại nếu thắng, 100 nếu hòa, 60 nếu thua. Kho trống giới hạn số nhận thực tế. Bang chiến không lấy tài nguyên của làng thủ hay thay đổi Cúp PvP. Thời gian, cách ghép và mức thưởng là quy ước bản thử.

| API | Thao tác |
| --- | --- |
| `GET /api/clan` | Danh sách bang, thành viên, đơn gia nhập, yêu cầu và kho viện |
| `POST /api/clan/action` | `create`, `join`, `approve`, `decline`, `leave`, `request`, `cancel_request`, `donate` |
| `GET /api/war` | Hàng ghép, pha chiến, đội hình, lượt còn lại, bảng sao và thưởng |
| `POST /api/war/action` | `queue`, `leave_queue`, `start`, `deploy_troop`, `end` |

Các lệnh ghi yêu cầu `Idempotency-Key`. Ghép và chốt bang chiến dùng khóa giao dịch. Thưởng có khóa duy nhất theo bang chiến và người nhận. Điểm của cả hai phía được tính từ kết quả do server mô phỏng.

Đã thử duyệt đơn, từ chối người ngoài bang, chống gửi trùng, sức chứa Nhà Bang, trừ viện công khi thả, viện thủ tự xuất quân, ghép bang, khóa đội hình, chặn đánh trong pha chuẩn bị và vượt lượt, chọn kết quả tốt nhất và phát thưởng một lần. Đã kiểm tra giao diện Chrome từ tạo bang, ghép, tấn công đến tải lại và kết thúc lượt. Các bài kiểm thử dịch mốc thời gian trên fixture để xác minh chuyển pha và chốt kết quả.

## Mốc 7A · Nhiệm vụ người mới và nhận thưởng

Trong cổng làng, mở **Nhiệm vụ người mới**. Bốn bước của chuỗi thử nghiệm `OnboardingV1` là:

| Bước | Điều kiện máy chủ xác nhận | Thưởng |
| --- | --- | --- |
| 1 | Thu được tài nguyên từ một mỏ | 50 Dầu |
| 2 | Một công trình xây mới đã hoàn thành | 60 Dầu |
| 3 | Ít nhất một đơn vị đã huấn luyện xong và vào kho quân | 50 Vàng |
| 4 | Một trận PvE đã kết thúc sau khi thả ít nhất một quân | 80 Vàng, 80 Dầu, 10 G |

Có thể hoàn thành các việc ngoài thứ tự, nhưng nhận thưởng tuần tự. Những điều kiện đã có bằng chứng trên làng cũ được ghi nhận khi làng nhận chuỗi lần đầu. Bằng chứng gồm giao dịch thu mỏ, việc xây mới đã hoàn tất, quân còn trong kho và trận PvE đã thả quân rồi kết thúc. Chuỗi và mức thưởng là quy ước dành cho backend thử.

`GET /api/village` trả `onboarding.program` và `onboarding.steps`. Mỗi mục có tiến độ, thời điểm hoàn thành và nhận thưởng, cờ `claimable` cùng phần chỗ chứa thiếu theo tài nguyên. Để nhận thưởng, gửi `POST /api/onboarding/claim` với header `Idempotency-Key` và JSON:

```json
{"objective_id":42}
```

Server lưu bản chụp luật theo làng trong `onboarding_assignments`. Bảng `objective_events` ghi mã nghiệp vụ duy nhất theo làng. Sự kiện và cập nhật tiến độ dùng chung giao dịch với trò chơi. Với hàng huấn luyện, chỉ lần chuyển quân đầu tiên của một lô được tính cho nhiệm vụ này, dù các đơn vị về kho từng lượt.

Nếu bất kỳ tài nguyên nào không còn đủ chỗ, server từ chối toàn bộ lượt nhận. Không cộng riêng G hoặc tài nguyên khác, và không đánh dấu đã nhận. Có thể dùng bớt tài nguyên hoặc nâng kho rồi thử lại. Sau khi nhận thành công, gửi lại cùng mã trả kết quả đã ghi. Dùng mã mới với nhiệm vụ đã nhận trả `already_claimed` mà không cộng lại.

Kiểm tra đã chạy: nhận với kho đầy rồi thử lại, nhiệm vụ chưa hoàn thành, nhận sai thứ tự, đọc nhiệm vụ của tài khoản khác, hai yêu cầu nhận đồng thời trên nhiều tiến trình PHP, gửi lại cùng mã, hoàn tất công trình, ra quân theo đồng hồ thật, kết thúc trận trắng, kết thúc trận đã thả quân, thưởng nhiều loại tài nguyên và lưu tiến độ sau khi tải lại.

## Mốc 7B · Kho vật phẩm, vật cản và G

Trong cổng làng, mở **Vật phẩm và thợ xây**. Làng có thể nhận một túi khởi đầu gồm **một vật phẩm +100 Vàng và một vật phẩm +100 Dầu**. Đây là hai vật phẩm thử nghiệm có mức thưởng phù hợp với kho đầu game. Mỗi túi cấp một lần theo làng. Vật phẩm được dùng toàn bộ một đơn vị mỗi lượt. Nếu hết hạn hoặc kho không đủ chỗ, vật phẩm vẫn nằm trong kho và yêu cầu bị từ chối.

- **Dọn chướng ngại.** Chọn vật cản trên lưới hoặc danh sách rồi bấm dọn. Chi phí và thời gian lấy từ `Obstacle`. Việc dọn chiếm thợ và giữ ô đến khi hoàn tất. Hoàn tất ghi EXP một lần và giải phóng toàn bộ footprint. Vật cản có thưởng Dầu/Dầu đen tạo một phiếu nhận thưởng; nếu thiếu chỗ chứa, phiếu còn nguyên để nhận lại. Các cấu hình hiện có không định nghĩa G trực tiếp khi dọn.
- **Mua Nhà Thợ Xây.** Chọn ô trống trên lưới rồi bấm đặt nhà. Giá lần lượt cho thợ thứ 2–5 là 500, 1.000, 2.000 và 4.000 G theo `BuilderHut`. Mua thành công đặt một nhà và mở thêm một thợ ngay. Server kiểm tra lại thứ tự mua, footprint, G và giới hạn năm trước khi ghi.
- **Hoàn thành nhanh.** Chọn một việc xây, nâng cấp hoặc dọn đang chạy, bấm **Xem giá G** rồi **Xác nhận dùng G**. Giá theo Utility::getCostToBuyTime trong APK. Mỗi tuần trọn vẹn tính 2.000 G. Phần dư từ 1 đến 60 giây tính 2 G, sau đó nội suy tuyến tính và làm tròn xuống giữa các mốc 60 giây, 1 giờ, 1 ngày, 7 ngày ứng với 2, 40, 520, 2.000 G. Khi xác nhận lấy giá thấp hơn giữa giá đã báo và giá hiện tại. Báo giá hiệu lực tối đa 15 giây hoặc đến lúc việc hoàn thành, tùy thời điểm nào tới trước. Mỗi làng có một báo giá mới nhất. Báo giá chỉ áp dụng cho đúng việc tại thời điểm phát hành. Nếu việc đã hoàn thành tự nhiên, server từ chối trừ G. Hàng huấn luyện, chế phép và nghiên cứu dùng luồng riêng.

`GET /api/village` trả `items` và `builder_tools`. Các lệnh gửi tới `POST /api/village/action` với `Idempotency-Key`:

| `action` | Trường thêm |
| --- | --- |
| `starter_items` | Không cần |
| `use_item` | `item_id` |
| `clear` | `object_id` |
| `claim_obstacle` | `object_id` của vật cản đã dọn |
| `buy_builder` | `slot`, `x`, `y` |
| `cancel_job` | `object_id` và `job_ref` của thợ đang làm việc trong `village.builders` |
| `quote_finish` | `object_id` của việc đang chạy |
| `quick_finish` | `quote` từ báo giá |

Hủy dọn trả lại chi phí đã trừ. Hủy xây hoặc nâng cấp hoàn một nửa, làm tròn xuống theo từng tài nguyên. Máy chủ đối chiếu giao dịch gốc, giữ công việc nếu kho thiếu chỗ nhận tiền hoàn và vô hiệu báo giá G sau khi hủy. Bước tân thủ bắt buộc vẫn áp dụng giới hạn hành động.

Nhận túi, dùng vật phẩm, mua thợ và hoàn thành nhanh được chốt cùng thay đổi kho hoặc sổ G trong giao dịch của làng. Phiếu dọn dùng ID vật cản làm khóa duy nhất. Đã kiểm thử trên nhiều tiến trình PHP: nhận túi đồng thời, dùng lại vật phẩm, kho đầy, vật phẩm hết hạn, mua thợ đồng thời, giới hạn năm, báo giá hết hạn, việc tự hoàn thành trước xác nhận, hai lần xác nhận cùng báo giá và nhận thưởng dọn lại.

## Mốc 7C · Nhiệm vụ ngày và sự kiện

Mở **Sự kiện** trong cổng làng để xem hai nhiệm vụ ngày đang có, các đợt sắp mở và các đợt đang diễn ra. Bộ nhiệm vụ ngày xoay vòng ba nhóm. Mỗi kỳ mở lúc **00:00 giờ Việt Nam**, kết thúc ngay trước 00:00 ngày sau. Nhiệm vụ và mức thưởng trong `DailyScheduleV1` là cấu hình bản thử dựa trên các thao tác server đã hỗ trợ. `DailyQuest` gốc vẫn nằm trong danh mục tham khảo.

- Tiến độ lấy từ bốn sự kiện server ghi cùng giao dịch gameplay: thu mỏ, hoàn thành xây mới, đơn vị đầu của lô huấn luyện về kho, hoặc kết thúc PvE sau khi đã thả quân. Sự kiện gameplay có khóa duy nhất. Thời điểm hoàn thành thực tế quyết định ngày và đợt sự kiện nhận tiến độ, kể cả công việc được đối soát sau nửa đêm.
- Lịch sự kiện lưu theo UTC và hiển thị theo giờ Việt Nam. Đợt có trạng thái nháp, đã lên lịch hoặc hủy. Với đợt đã lên lịch, server tự hiển thị sắp mở, đang mở hoặc đã đóng theo đồng hồ. Luật và thưởng được chụp vào đợt và giữ nguyên từ lúc lên lịch. Các lịch lịch sử không tham gia luồng mở sự kiện này.
- Chỉ nhận thưởng trong cửa sổ nhiệm vụ, gồm thời điểm mở và trước thời điểm đóng. Đóng hoặc hủy sẽ chặn các lần nhận chưa chốt. Nếu kho đầy trong thời hạn, toàn bộ thưởng vẫn chờ và có thể nhận lại sau. Khi việc nhận đã thành công, gửi lại cùng yêu cầu hoặc dùng mã mới vẫn không cộng thêm tài nguyên.

### Quản lý lịch

Chỉ cấp quyền cho tài khoản đã đăng ký và do người vận hành chọn:

```bash
backend/bin/event-operator grant ten_tai_khoan
backend/bin/event-operator revoke ten_tai_khoan
```

Sau khi cấp quyền, tải lại cổng làng để thấy **Lịch sự kiện**. Chọn mẫu thử thách, nhập tên, số lượt, giờ mở và giờ đóng. Lưu nháp rồi bấm **Lên lịch**. Có thể sửa khi còn nháp hoặc hủy trước khi đợt đóng. Mọi lần lưu, lên lịch và hủy ghi người thực hiện và nội dung vào `event_admin_actions`.

| API | Nội dung |
| --- | --- |
| `GET /api/village` | `timed_objectives` chứa kỳ ngày, tiến độ, phần thưởng và các đợt sự kiện |
| `POST /api/village/action` | `{"action":"claim_timed","objective_id":42}` để nhận thưởng |
| `POST /api/events/manage` | `save_draft` với `title`, `template`, `target`, `starts_at`, `ends_at` và `event_id` nếu sửa. `schedule` hoặc `cancel` nhận `event_id` |

API quản lý nhận dấu thời gian Unix theo giây. Cả hai API ghi dùng `Idempotency-Key`. Các đợt mở đóng thật khi nghiệm thu đã chạy trên MariaDB thử riêng. Đã kiểm tra đổi ngày, công việc tới hạn trước nửa đêm, tiến độ ngoài cửa sổ, giữ luật sau lên lịch, quyền quản trị, hủy sự kiện, nhận sau hạn và hai yêu cầu nhận đồng thời.

## Hướng dẫn tân thủ theo cảnh

Tài khoản đăng ký mới có luồng hướng dẫn riêng ngay trên cổng làng. Làng tạo trước migration giữ luồng hiện tại. Hướng dẫn yêu cầu đặt đúng Pháo `DEF_1`, chờ thợ hoàn thành, xem một đợt bot đánh bản chụp làng rồi dùng quân tập trận ở Đồn tiền tiêu để phản công. Trận thủ không làm mất công trình, tài nguyên hay Cúp thật. Bố cục thả bot và đội hình bot của đợt thủ là quy ước bản thử. Trận phản công dùng màn tập trận đã có.

Nhận ít nhất một sao và kết thúc trận phản công sẽ tự cộng **50 G** đúng một lần, tách khỏi thưởng PvE thông thường. Nếu đạt 0 sao, có thể thử lại. Tải lại hoặc đăng nhập từ phiên khác tiếp tục bước server đang lưu. Gửi lặp lệnh bắt đầu đợt thủ trả về cùng đợt hoặc kết quả đã lưu.

- `GET /api/village` trả bước hiện tại tại `tutorial`. Làng cũ nhận `null`.
- `GET /api/tutorial` trả bước và trạng thái mô phỏng của đợt thủ.
- `POST /api/tutorial/defense` với JSON `{}` bắt đầu đợt thủ sau khi xây xong Pháo.
- Phản công dùng `POST /api/pve/action` với `army_mode: "trial"`. Bảng `starter_tutorials` giữ ID Pháo, bản chụp đợt thủ, ID trận phản công và trạng thái đã hoàn thành.

Migration `database/thoiloan/tutorial.sql` cần được áp dụng trước khi bản API tương ứng lên host.

### Phát triển làng sau phản công

Sau khi thắng trận phản công, hướng dẫn tiếp tục qua năm mốc: mua Nhà Thợ Xây thứ hai, hoàn thành Kho Vàng, hoàn thành Kho Dầu, hoàn tất ít nhất một đơn vị huấn luyện và nâng Nhà Chính lên cấp 2. Nếu làng chưa có Nhà lính, bước huấn luyện dẫn đến dựng Nhà lính trước. Các nút gợi ý đi đến thao tác hoặc công việc đang chạy. Chi phí và thời gian xây, huấn luyện và nâng cấp dùng quy tắc hiện có.

Lúc bước nâng Nhà Chính mở, làng nhận một lần số Vàng còn thiếu cho giá nâng cấp lên cấp 2, trong giới hạn kho. Nếu đã bắt đầu nâng hoặc đã lên cấp 2, không cấp phần hỗ trợ này. Khi Nhà Chính cấp 2 hoàn thành, chuỗi cấp 50 G một lần. Đây là thưởng bản thử, tách với 50 G của trận phản công. Cả hai khoản của phần phát triển làng đi qua sổ tài nguyên trong giao dịch chuyển bước.

`GET /api/village` trả `tutorial.post_stage`, `post_supply_gold`, `post_completed_at` và `village_reward_g`. Tiến độ dựa trên công trình đã hoàn thành và sự kiện quân về kho. Làng đã phản công xong có thể tiếp tục ngay. Các thao tác đã thực hiện được tính khi server có dữ liệu xác nhận. Áp dụng migration `database/thoiloan/tutorial_v2.sql` trước khi cập nhật API.

### Chat bang và cấu hình mở rộng

- `GET /api/clan` trả 50 tin gần nhất trong bang của tài khoản. `POST /api/clan/action` hỗ trợ `chat` với `message` và `share_replay` với `battle_id`. Dùng `Idempotency-Key` cho mỗi tin. Chỉ người tham gia trận PvP đã chốt có thể chia sẻ. Thành viên xem qua `GET /api/clan/replay?message_id=…`.
- `GET /api/catalog/expansion?mode=…` hỗ trợ `clan_challenge`, `arena`, `world_islands`, `resource_island` và `uranium`. Dữ liệu đọc từ danh mục XAPK đã nhập. Endpoint Uranium trả thêm yêu cầu cấp và sức chứa của Đền Thờ.
- `GET /api/arena2/teams` trả ba ô đội hình và ô đang chọn. `POST /api/arena2/teams/action` dùng `Idempotency-Key`, nhận `{"action":"save","slot":1,"troops":[{"code":"ARM_1","quantity":2}],"spells":[]}` hoặc `{"action":"select","slot":1}`. Nhà Chính cấp 8 mở chức năng theo `Arena2.json`. Khi lưu, API kiểm tra sức chứa quân và phép theo công trình làng. Lưu đội hình chưa mở ghép trận.

Áp dụng `clan_chat.sql` và `arena_teams.sql` trước khi tải bản backend mới lên host. Bảng chat cần `utf8mb4` để lưu tiếng Việt.

`GET /api/uranium` trả số dư cá nhân, Đền Thờ đã hoàn thành và số dư của bang hiện tại. Các công trình thuộc nhóm Hoàng đế, Nữ hoàng, Đền Thờ và Đại Pháp Sư dùng điều kiện Nhà Chính và chi phí từ danh mục. Chi phí Uranium được ghi sổ cùng giao dịch nâng cấp. Áp dụng `uranium.sql` trước khi triển khai. Phần này chưa cấp Uranium qua cửa hàng, cống hiến hoặc đảo, và chưa mở chiến đấu anh hùng.

### Mua Uranium và kỹ năng bang

- `GET /api/uranium/shop` trả cấu hình mua, tuần mua đang áp dụng nếu có, tổng tuần và kỹ năng theo tài khoản. `POST /api/uranium/action` nhận `{"action":"buy","quantity":100}` hoặc `{"action":"upgrade_skill","skill_id":2,"expected_level":0}` cùng `Idempotency-Key`.
- Chế độ mua theo nấc dùng `Uranium.config`. Mỗi 100 Uranium cá nhân giá 50 G. Khi thuộc bang, client gốc hiển thị 1.000 Uranium cống hiến thêm. Server ghi G, tiền cá nhân, tiền bang và tổng mua trong cùng một giao dịch. Khi phần cống hiến vượt giới hạn tuần hoặc kho bang, hệ thống giữ giao dịch ở trạng thái chưa thực hiện. Chưa xác minh quy tắc xử lý phần dư của server gốc.
- `uranium_purchase_weeks` dùng mốc Unix UTC do vận hành nhập sau khi xác minh lịch tuần gốc. Chỉ xử lý khi có đúng một khoảng `starts_at <= hiện tại < ends_at`. Migration để trống lịch, do đó host giữ cửa hàng đóng cho người chơi thường. Dữ liệu VIP và giá gói ở đường cửa hàng khác chưa được áp dụng.
- Cấp kỹ năng lưu theo tài khoản. Người có Nhà Chính cấp 7 và đang trong bang có thể nâng đến cấp bang hiện tại. Giá và giá trị hiệu ứng lấy từ `ClanSkill.json`. Thao tác trừ Uranium cá nhân, không lấy từ quỹ bang. API và portal hiện lưu cấp và hiển thị dữ liệu, chưa áp hiệu ứng vào mô phỏng trận. Chưa xác minh việc reset kỹ năng khi đổi bang, nên việc đổi bang chưa sửa dữ liệu cấp đã học.
- Áp dụng `uranium_shop_skills.sql` trước khi triển khai. Không nạp lịch thử vào thời điểm phục vụ người chơi.


### Xây tường và kho đầy

`POST /api/village/action` nhận `{"action":"build_walls","x":15,"y":16,"dx":1,"dy":0,"count":3}`. Hướng là một trong bốn vectơ đơn vị trên lưới. Cần thợ rảnh như lệnh xây lẻ. Giá, giới hạn và thời gian lấy từ Wall và TownHall. Kiểm tra cả hàng trước khi ghi, khóa theo làng và ghi một lần trừ tiền cho mỗi yêu cầu. Bản chụp trả về `wall_remaining`. Mỏ còn tài nguyên khi hết chỗ sẽ mở menu công trình. Khi còn một phần chỗ trống, lệnh thu để lại phần dư trong mỏ.

Kiểm thử tại máy cục bộ với `node web-android/tests/economy.cjs` từ thư mục gốc khi có Playwright và XAMPP. Bài thử tạo tài khoản riêng.

### Cấp tài khoản

`GET /api/village` trả `village.experience` gồm `level`, `xp` trong cấp hiện tại, `next_xp` cần cho cấp kế tiếp (0 ở cấp tối đa), `total_xp` và `sources`. Cấp tài khoản độc lập với Nhà Chính. Mỗi lần lên cấp trừ mốc tương ứng trong LevelUser và giữ phần dư.

Dữ liệu được tính lại từ các cấp công trình đã hoàn thành (trừ bố cục tân thủ), biên nhận dọn vật cản và lịch sử cho quân viện. Mỗi cấp công trình dùng phần nguyên căn bậc hai thời gian xây theo cấu hình tính bằng giây. Mỗi lính viện dùng số chỗ ở trong TroopBase. Làng cũ chỉ khôi phục được phần kinh nghiệm có dữ liệu đối chiếu. Nếu sau này hỗ trợ bán nhà, thay đổi bảng thời gian xây hoặc xóa lịch sử, cần lưu riêng kinh nghiệm trước khi thay đổi dữ liệu.

`village.building_limits` cho biết giới hạn theo Nhà Chính của các mã còn có thể xây trong cửa hàng.
