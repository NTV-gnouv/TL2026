# Kế hoạch backend Thời Loạn

## Mục tiêu bản đầu

Một người chơi mới có thể tạo tài khoản và nhận làng từ mẫu `InitGame`, thu Vàng và Dầu, xây hoặc nâng cấp công trình, huấn luyện quân, rồi vào một trận PvE thả quân theo vị trí và thời điểm. Máy chủ lưu tiến độ và xác nhận kết quả. Các mốc PvP, bang hội và sự kiện mở rộng từ vòng chơi này.

Backend phát triển bằng PHP, dùng MariaDB của XAMPP và cung cấp API JSON cho client. Mỗi thao tác thay đổi tài nguyên, bố cục hoặc quân đội cần được xử lý trong giao dịch. Thời gian xây dựng, huấn luyện và chiến đấu tính theo đồng hồ máy chủ. Những thông số lấy từ APK được ghi nguồn. Các luật được thiết kế khi thiếu dữ liệu gốc cần được đánh dấu rõ trong tài liệu của mốc.

## Tiến độ

| Mốc | Phạm vi | Trạng thái |
| --- | --- | --- |
| 0 | Schema và danh mục gốc | **Hoàn thành.** MariaDB có 31 bảng, 785 mục danh mục, 58 bộ cấu hình, một mẫu làng và 50 mục chiến dịch |
| 1 | Nền API, tài khoản và tạo làng | **Hoàn thành.** Đăng ký tự tạo làng, đăng nhập và tải lại đã qua kiểm tra API và Chrome |
| 2 | Kinh tế, công trình và thợ xây | **Đã xong phần lõi.** Thu tài nguyên, đặt, dời và nâng cấp. Còn mua thợ, hoàn thành nhanh bằng G và dọn vật cản |
| 3 | Huấn luyện, phép và nghiên cứu | **Hoàn thành luồng cơ bản.** FIFO, sức chứa, cấp mở khóa, một nghiên cứu mỗi làng và kho theo cấp |
| 4 | Phiên trận, mô phỏng và PvE đầu tiên | **Hoàn thành màn tập trận đầu tiên.** Có thả quân theo vị trí và thời điểm, máy chủ mô phỏng, chấm sao và chốt thưởng |
| 5 | PvP, Cúp và bảo vệ căn cứ | **Hoàn thành luồng PvP bản thử.** Ghép theo Cúp, lưu bản chụp, chiến lợi phẩm và Cúp chốt trong giao dịch, khiên, bảng Cúp và nhật ký |
| 6 | Bang hội, quân viện và bang chiến | **Hoàn thành luồng bản thử.** Gia nhập, viện công/thủ, ghép cùng quy mô, chấm sao và chốt thưởng |
| 7A | Nhiệm vụ người mới và nhận thưởng | **Hoàn thành.** Bốn bước từ thu mỏ đến PvE. Giữ phần thưởng khi kho đầy và chặn nhận trùng |
| 7B | Vật phẩm và các thao tác dùng G | **Hoàn thành luồng bản thử.** Túi khởi đầu, dọn vật cản, mua thợ và báo giá hoàn thành nhanh |
| 7C | Nhiệm vụ ngày và lịch sự kiện | **Hoàn thành luồng bản thử.** Đổi ngày giờ Việt Nam, nháp/lên lịch/hủy, tiến độ và thưởng dùng cửa sổ thời gian |
| 8 | Vận hành máy chủ và nghiệm thu bản thử kín | Chưa triển khai |
| 9 | Mở rộng chiến dịch và luật chiến đấu | Chưa triển khai. Hiện có một màn tập trận |
| 10 | Xét duyệt và liên kết tài khoản | Chưa triển khai. Giữ `accounts.id` làm định danh chung |
| 11 | Thanh toán thử nghiệm và đối soát | Chờ chọn nền tảng và hợp đồng tích hợp |
| 12 | Nghiệm thu phát hành | Chưa triển khai |

## Mốc 1 · Nền API và tạo làng

- Dựng entry point PHP, cấu hình kết nối MariaDB, script chạy cục bộ, endpoint kiểm tra tình trạng và định dạng phản hồi JSON nhất quán.
- Thêm migration có phiên bản cho phiên đăng nhập. Cài tài khoản database riêng cho tiến trình chạy API. Tách thông tin kết nối khỏi mã nguồn.
- Làm đăng ký, đăng nhập, đăng xuất và tải hồ sơ. Dùng hàm băm mật khẩu chuẩn của PHP.
- Trong giao dịch tạo người chơi, sao chép đúng số dư, kích thước, công trình, chướng ngại, các ô bị chiếm và số thợ từ mẫu được nhập. Cung cấp API đọc làng và danh mục cần để client vẽ bản đồ.
- **Nghiệm thu.** Tài khoản mới nhận đúng một làng 42×42, 5 công trình, 57 chướng ngại và một thợ. Tải lại thấy cùng trạng thái. Hai yêu cầu khởi tạo đồng thời không tạo thêm làng. Người chơi A chỉ đọc và sửa làng của A qua API hồ sơ.

## Mốc 2 · Kinh tế, công trình và thợ xây

- Làm thu tài nguyên theo thời gian, tính sức chứa kho và phần còn trong mỏ. Khai thác và thu tài nguyên cập nhật số dư cùng sổ biến động.
- Làm dựng mới, di chuyển, dọn chướng ngại và nâng cấp. Kiểm tra footprint, ranh giới, số lượng, cấp Nhà Chính, tài nguyên và thợ rảnh trong cùng giao dịch. Cập nhật nguyên vùng chiếm chỗ khi di chuyển và lưu thời điểm hoàn thành.
- Làm mua Nhà Thợ Xây và hoàn thành nhanh bằng G sau khi xác minh quy tắc giá. Giới hạn đồng thời theo số thợ đang sở hữu, tối đa năm.
- **Nghiệm thu.** Có thể xây, di chuyển, thu hoạch và nâng cấp từ API. Công trình ở ngoài bản đồ hoặc đè lên ô đã chiếm bị từ chối. Gửi lại lệnh không trừ tiền hai lần. Việc đến hạn hoàn thành đúng một lần sau khi máy chủ khởi động lại.

## Mốc 3 · Huấn luyện, phép và nghiên cứu

- Làm hàng huấn luyện theo trại, sức chứa doanh trại và hàng chế phép. Tính chi phí, thời gian, đơn vị mở khóa, giới hạn chỗ và chuyển thành phẩm vào kho quân.
- Làm nghiên cứu theo cấp phòng thí nghiệm. Xác định hiệu lực cấp mới với quân đang có và lưu cấp quân/phép sẽ dùng khi bắt đầu trận.
- Đối chiếu những trường có nhiều nguồn, ví dụ thời gian huấn luyện từ `TroopBase` và `Troop2`, trước khi áp dụng cho mỗi chế độ.
- **Nghiệm thu.** Hàng đợi xử lý đúng thứ tự, dừng khi hết chỗ theo quy tắc đã chốt, từ chối đơn vị chưa mở khóa và không sinh quân hai lần khi có nhiều yêu cầu đồng thời.

## Mốc 4 · Phiên trận và PvE đầu tiên

- Chọn một màn đã xác minh được bố cục phòng thủ. Nếu thiếu dữ liệu, tạo đúng một màn kiểm thử, ghi nguồn là bố cục mới và dùng nó để nghiệm thu mô phỏng.
- Khi vào trận, máy chủ lưu bố cục phòng thủ, đội quân/phép xuất trận, phiên bản luật và seed nếu cần. Client gửi lệnh thả quân/phép có vị trí và thứ tự. Máy chủ kiểm tra số lượng còn lại, vùng thả, thời gian và thứ tự.
- Mô phỏng bước thời gian cố định. Bắt đầu từ cận chiến, đánh xa và ưu tiên công trình phòng thủ. Bổ sung đường đi, tường, sát thương, bẫy và phép theo các tình huống kiểm thử.
- Chốt kết quả và trả báo cáo từ mô phỏng. Lưu tiến trình PvE và cộng thưởng trong một giao dịch. Kiểm tra bốn trường hợp sao đã chốt gồm phá riêng Nhà Chính, đạt riêng 50%, đạt cả hai và đạt 100%. Xác minh cách tính mẫu số và làm tròn.
- **Nghiệm thu.** Người chơi mới tự đi từ tạo làng đến kết thúc một trận thời gian thực. Cùng bản chụp và chuỗi lệnh cho cùng kết quả. Client không thể tự nhập số sao hoặc phần thưởng. Kết thúc lại một phiên không phát thưởng hai lần.

## Mốc 5 · PvP, Cúp và bảo vệ căn cứ

- Chốt tiêu chí ghép trận, phí tìm, thời hạn giữ mục tiêu, khiên và điều kiện được tấn công. Khi chiến đấu sử dụng bản chụp phòng thủ thay cho trạng thái làng đang chỉnh sửa.
- Làm chuyển tài nguyên, cộng/trừ Cúp, lịch sử tấn công/phòng thủ và đọc lại trận. Xác định quy tắc chiến lợi phẩm khi 0 sao và các tình huống mất kết nối.
- **Nghiệm thu.** Hai tài khoản có thể công và thủ. Sửa làng sau khi trận bắt đầu không đổi bản chụp đang đánh. Kết quả cập nhật cả hai làng đúng một lần và nhất quán khi nhiều trận kết thúc gần nhau.

## Mốc 6 · Bang hội, quân viện và bang chiến

- Làm tạo và gia nhập bang, vai trò, quyền duyệt, yêu cầu quân viện, gửi viện và sức chứa Nhà Bang. Tách vòng đời quân viện khi tham chiến và khi thủ căn cứ.
- Làm đăng ký và chụp danh sách bang chiến, pha chuẩn bị, pha đánh, lượt đánh, tổng sao, phân thắng hòa và nhận thưởng.
- **Nghiệm thu.** Không gửi viện sang bang khác hoặc vượt sức chứa. Hai bang thử có thể hoàn thành một vòng từ đăng ký đến chốt kết quả. Thay đổi thành viên giữa kỳ không làm sai danh sách đã chốt.

## Phần còn lại và thứ tự triển khai

**7A–7C đã hoàn thành ở mức bản thử.** Mốc kế tiếp là **8**, vận hành và bản thử kín. Bản thử kín ghép các mốc 7 và 8 với một nhóm người chơi nhỏ. Có thể nghiên cứu bố cục chiến dịch ở mốc 9 song song, vì 50 mục gốc hiện chỉ có metadata. Việc mở đăng ký rộng hoặc nạp tiền là quyết định phát hành riêng. Mốc 11 cần hợp đồng tích hợp do chủ dự án chọn.

### 7A · Nhiệm vụ người mới và nhận thưởng

1. Chọn chuỗi nhiệm vụ đầu tiên gắn với các thao tác đã chạy được. Khởi đầu bằng thu tài nguyên, xây hoặc nâng cấp một công trình, hoàn tất huấn luyện và kết thúc PvE. Đối chiếu `NewUserQuest` và `SideQuest` để xác định nhiệm vụ nào ánh xạ được. Đánh dấu các mục thử tự thiết kế.
2. Bổ sung định danh sự kiện gameplay. Ghi từ điểm server xác nhận thao tác đã thành công trong cùng giao dịch với thay đổi gốc. Với việc hoàn thành theo thời gian, khóa duy nhất gồm mã việc và mốc hoàn thành để đọc làng nhiều lần vẫn chỉ tính một lượt.
3. Dùng `player_objectives` để lưu tiến độ và trạng thái. Thêm API xem, nhận thưởng và lịch sử nhận. Giữ bản chụp cấu hình phần thưởng khi giao nhiệm vụ.
4. Nối lần nhận thưởng với sổ biến động. Chốt chính sách kho đầy trước khi bật thưởng. Với bản thử, có thể giữ phần thưởng chờ nhận nếu kho chưa đủ chỗ, để tránh đánh dấu đã nhận khi người chơi chưa thực nhận.

**Nghiệm thu.** Tài khoản mới làm hết chuỗi từ xây làng đến một trận PvE. Chơi lại, tải lại và gửi trùng chỉ tăng tiến độ một lần cho cùng thao tác. Hai yêu cầu nhận đồng thời tạo một kết quả. Có kiểm thử kho đầy và lưu tiến độ qua khởi động lại.

### 7B · Vật phẩm, vật cản và các thao tác dùng G

1. Làm kho vật phẩm với mã, số lượng, hạn dùng và nguồn cấp. Chọn một vật phẩm có tác dụng đo được để kiểm thử luồng dùng, ví dụ tài nguyên hoặc giảm thời gian chờ khi đã chốt công thức. Ghi mã thao tác và ví tài nguyên liên quan.
2. Dọn vật cản dùng một thợ, chiếm ô đến lúc việc hoàn thành, sau đó trả ô và cấp thưởng dựa trên bảng đã đối chiếu.
3. Mua Nhà Thợ Xây tăng một ô thợ, giá theo thứ tự sở hữu và giới hạn năm. Cập nhật số dư G, công trình trên bản đồ và ô thợ trong cùng giao dịch. Xác nhận giá và quy tắc đặt móng trước khi bật.
4. Hoàn thành nhanh bằng G dùng báo giá có thời hạn theo việc đang chạy. Chốt công thức giá đã xác minh hoặc quy ước riêng cho môi trường thử. Kiểm tra việc chưa hoàn thành tại thời điểm trừ G và dùng cùng hàm hoàn tất với luồng theo thời gian.

**Nghiệm thu.** Một việc đến hạn trong lúc bấm hoàn thành nhanh chỉ hoàn tất một lần. Mua đồng thời không vượt năm thợ. Dọn vật cản trả đúng ô. Vật phẩm hết hạn hoặc không đủ số lượng bị từ chối. Tồn kho và sổ G khớp sau mọi thao tác.

### 7C · Nhiệm vụ ngày và lịch sự kiện

1. Tạo nhiệm vụ ngày từ `DailyQuest` cho các mục có sự kiện gameplay sẵn. Định danh theo tài khoản, chu kỳ và nhiệm vụ. Thống nhất múi giờ hiển thị trước khi thử việc đổi ngày.
2. Tổ chức sự kiện bằng `event_runs` với trạng thái nháp, lịch chạy, luật đã chụp và tham số phát thưởng. Ngày cũ trong XAPK chỉ dùng để đối chiếu.
3. Thêm quyền quản trị để lên lịch hoặc hủy đợt chạy và nhật ký thay đổi. Chốt một sự kiện ngắn để thử cửa sổ tham gia, hạn nhận thưởng và tình huống đang chơi lúc sự kiện đóng.

**Nghiệm thu.** Người chơi hoàn thành một nhiệm vụ qua mốc đổi ngày và một sự kiện từ mở đến đóng. Luật đã chụp vẫn áp dụng khi người quản trị sửa bản nháp kế tiếp. Không có đợt lịch sử tự kích hoạt và không phát thưởng trùng.

### 8 · Vận hành và bản thử kín

1. Dùng môi trường thử riêng chạy HTTPS. Cấu hình tài khoản ứng dụng, máy chủ PHP, tiến trình tự khởi động lại và thư mục public. Giữ bản phát triển cục bộ để tái hiện lỗi.
2. Đưa các thay đổi schema về migration có phiên bản, kiểm tra trên database vừa cài và bản sao dữ liệu đang dùng. Kiểm tra sao lưu, khôi phục MariaDB và quy trình quay lui.
3. Chạy tiến trình định kỳ đối soát các việc đến hạn, trận bỏ dở, bang chiến và lịch sự kiện. Hàm đối soát dùng cùng giao dịch với API đọc trạng thái. Nhật ký gắn mã yêu cầu và có chỉ số theo dõi lỗi hoặc việc bị kẹt.
4. Chạy kiểm thử tích hợp với tài khoản mới và tài khoản có dữ liệu cũ. Ưu tiên truy cập chéo tài khoản, đồng thời, gửi trùng lệnh, mất kết nối trong trận, giới hạn tài nguyên và vòng đời đăng nhập. Thử tải trên nhóm nhỏ trước khi quyết định mức phát hành.

**Nghiệm thu.** Dựng mới và phục hồi từ bản sao lưu đều chạy được. Server khởi động lại giữa lúc xây hoặc chiến đấu vẫn giữ tiến độ và không ghi thưởng lặp. Hoàn thành kịch bản hai người và hai bang từ đăng nhập đến chốt thưởng trên môi trường thử. Ghi cấu hình, số người đồng thời và lỗi còn lại trước khi mời tiếp.

### 9 · Chiến dịch và luật chiến đấu còn thiếu

1. Đối chiếu dữ liệu TMX, script và các tệp bản đồ đã trích để tìm bố cục theo từng màn. Ưu tiên một cụm màn đầu có nguồn rõ ràng. Nếu chưa có bố cục đã xác minh, chỉ bật màn thử mới đã đánh dấu nguồn. Thêm tiến trình mở màn và kiểm tra thưởng lần đầu, phát lại và thoát giữa trận.
2. Hoàn thiện các phần chiến đấu còn thiếu theo nhóm nhỏ: bẫy, đánh diện rộng, không quân, hồi máu, phép, sau đó anh hùng và triệu hồi. Phiên bản mô phỏng và thông số đi cùng snapshot khi bắt đầu trận.
3. Hoàn thiện các phần PvP và bang còn hở như kiểm tra cân bằng ghép trận, chuyển quyền bang chủ, giải tán viện binh và báo cáo kết quả chi tiết.

**Nghiệm thu.** Có cụm PvE nhiều màn liên tiếp với đội hình và thưởng mở khóa rõ ràng. Cùng bản chụp và chuỗi lệnh cho cùng kết quả trong mỗi phiên bản engine. Mỗi nhóm cơ chế mới có một trận kiểm thử và kết quả mong đợi.

### 10 · Xét duyệt và liên kết tài khoản

1. Giữ `accounts.id` là khóa gắn với làng, ví G, bang và tiến trình. Thêm định danh bên ngoài, trạng thái xét duyệt, lịch sử thay đổi và API quản trị sau khi chủ dự án xác định nền tảng.
2. Định nghĩa trạng thái nào được đăng nhập, được chơi, được thanh toán hoặc bị giới hạn. Chốt cách chuyển tài khoản hiện có, thu hồi phiên và khôi phục truy cập.
3. Kiểm thử hai người cùng liên kết, thay đổi trạng thái khi đang đăng nhập và trường hợp nền tảng xét duyệt tạm mất kết nối.

**Nghiệm thu.** Tài khoản thử hiện tại liên kết được mà giữ cùng ID, làng và số dư. Thay đổi quyết định xét duyệt áp dụng đúng quyền đã định. Có nhật ký người thực hiện và thời điểm thay đổi.

### 11 · Thanh toán thử nghiệm và đối soát

1. Khi đã chọn nền tảng, xác định danh mục gói, định danh đơn, trạng thái và luồng xác nhận. Xây bộ kết nối sandbox trước. Liên kết giao dịch với `accounts.id`.
2. Xác nhận theo cơ chế chính thức của nền tảng đã chọn. Ghi trạng thái đơn và bút toán cấp G trong một giao dịch để gửi lại thông báo không cấp hai lần. Quy định xử lý đơn treo, hoàn tiền và tranh chấp trước khi bật tiền thật.
3. Làm báo cáo đối soát đơn, lần nhận thông báo và bút toán G. Quyền thao tác thủ công cần được ghi nhật ký.

**Nghiệm thu.** Sandbox thử thành công các ca hoàn tất, thất bại, thông báo lặp, thông báo đến sai thứ tự và hoàn tiền. Đối soát được đơn với bút toán G. Việc mở tiền thật là quyết định riêng sau nghiệm thu.

### 12 · Nghiệm thu phát hành

- Khoanh phạm vi phiên bản được mở cho người chơi và chạy lại toàn bộ kịch bản chính trên một bản dữ liệu sát thực tế. Chốt điều kiện mở, giới hạn tải và tình huống phải quay lui.
- Dựng quy trình hỗ trợ người chơi, xem nhật ký thay đổi, phục hồi dữ liệu và xử lý sự cố. Các thay đổi Cúp, thưởng và G từ công cụ hỗ trợ phải truy vết được.
- Chỉ mở phần tính năng đã qua kiểm thử tích hợp với client. Lưu kết quả thử tải, sao lưu/khôi phục và phiên bản schema, engine, cấu hình được phát hành.

**Nghiệm thu.** Có bản phát hành chạy được từ tài liệu, bộ kiểm tra chấp nhận đạt, sao lưu khôi phục được và người vận hành có thể quay lui khi phát hiện lỗi.

## Cách cập nhật sau mỗi mốc

Chỉ đánh dấu **Hoàn thành** sau khi đã triển khai và chạy các kiểm tra của mốc tương ứng. Sau mỗi mốc, cập nhật bảng tiến độ và gửi một báo cáo ngắn gồm phần đã chạy được, các kiểm tra đã qua, phần còn treo, cách thử và mốc kế tiếp. Những mốc dài được tách thành các phần độc lập có thể thử. Ví dụ mốc 2 có thể báo lần lượt theo thu hoạch, đặt công trình và nâng cấp.

### Nhật ký

- **Mốc 0 hoàn thành.** Đã đối chiếu trực tiếp MariaDB và xác nhận 31 bảng, 785 mục danh mục, 58 cấu hình và 50 màn có metadata. Đã thử giao dịch tạo làng mẫu, PvE, bang và nhiệm vụ rồi rollback. Hiện có 0 bố cục phòng thủ đã xác minh và 0 tài khoản người chơi trong database.

- **Mốc 1 hoàn thành.** Cổng PHP chạy cục bộ ở cổng 8787. Đã thêm bảng phiên `account_sessions` và tài khoản MariaDB dành cho API. Kiểm tra thấy làng 42×42 có đúng 5 công trình, 57 vật cản, 376 ô và một thợ. Đã thử tên trùng, đăng xuất, quyền đọc làng và đăng nhập lại. Xét duyệt và thanh toán là các tích hợp sau. Xem [cách chạy và các endpoint](backend/README.md).

- **Mốc 2, phần lõi hoàn thành.** API ghi sổ tài nguyên, kiểm tra ô chiếm và giữ việc theo thợ. Đã kiểm tra gửi lại cùng mã, kho đầy, sai ranh giới, xung đột ô, giới hạn công trình, thợ bận và hoàn tất đúng một lần qua các lần tải làng. Lưới tọa độ trong cổng tài khoản cho người chơi thử bốn thao tác. Còn dọn vật cản, mua thêm thợ và rút ngắn thời gian bằng G.

- **Mốc 3, luồng cơ bản hoàn thành.** API và cổng làng hỗ trợ huấn luyện quân thường/dầu đen, chế phép nhà máy và nghiên cứu. Đã kiểm tra FIFO và hoàn tất từng quân theo thời gian thật, khóa cấp, sức chứa, giá theo cấp và một nghiên cứu đang chạy. Anh hùng, triệu hồi và phép đặc biệt chờ luồng riêng.

- **Mốc 4 hoàn thành màn PvE đầu tiên.** Đồn tiền tiêu dùng bố cục tập trận mới vì chưa xác minh được bản đồ chiến dịch gốc. API mô phỏng 250 ms, xác thực lệnh thả, lưu snapshot và chốt thưởng lần thắng đầu theo sức chứa. Đã thử trận ba sao chạy theo thời gian thật, kết thúc ở 0 ms, hết giờ, cách ly tài khoản và bảo toàn thưởng khi gửi lại yêu cầu.

- **Mốc 5 hoàn thành luồng PvP bản thử.** Đã thử với ba tài khoản và nhiều tiến trình PHP. Server chọn mục tiêu hợp lệ, khóa làng đang bị công, thu phí đúng một lần và đối soát trận bỏ dở. Đã đánh trận trực tiếp, chuyển vàng và dầu, kiểm tra Cúp hai chiều, khiên, nhật ký và thao tác trên Chrome. Luật Cúp, chiến lợi phẩm và thời lượng khiên sử dụng giá trị bản thử được ghi trong hướng dẫn backend.

- **Mốc 6 hoàn thành luồng bản thử.** Có bang mở hoặc duyệt đơn, quân viện công/thủ, tự xuất quân phòng thủ, bang chiến 1–5 người và hai lượt mỗi thành viên. Đã thử tách kho viện, đóng băng trận địa, chấm kết quả tốt nhất mỗi làng địch, phân thắng hòa và thưởng một lần. Các mức thời gian và thưởng bản thử được ghi trong hướng dẫn.

- **Mốc 7A hoàn thành.** Đã nối thu mỏ, hoàn tất xây dựng, huấn luyện và PvE với chuỗi nhiệm vụ có bản chụp luật. Đã thử nhận thưởng khi kho đầy rồi giải phóng chỗ, nhận sai thứ tự, tải lại, gửi trùng và nhận đồng thời trên nhiều tiến trình PHP.

- **Mốc 7B hoàn thành luồng bản thử.** Có kho túi Vàng và Dầu, dọn chướng ngại và nhận thưởng, mua Nhà Thợ Xây tối đa năm thợ và báo giá hoàn thành nhanh cho việc thợ xây. Đã kiểm tra gửi lại và chạy đồng thời để không trừ G, không cấp vật phẩm và không cấp thưởng lần hai. Công thức báo giá và túi khởi đầu là quy ước bản thử.

- **Mốc 7C hoàn thành luồng bản thử.** Có nhiệm vụ ngày đổi lúc 00:00 theo giờ Việt Nam, đợt sự kiện có bản chụp luật, công cụ quản trị giới hạn quyền và lịch sử thay đổi. Đã kiểm tra đổi ngày, ghi nhận đúng thời điểm hoàn tất, tự mở/đóng trên đồng hồ thật, hủy, nhận sau hạn và chống cấp thưởng trùng.

- **Hướng dẫn vào làng cho tài khoản mới hoàn thành.** Có trạng thái từng bước, đặt Pháo, đợt bot đánh bản chụp và trận phản công. Đạt một sao mới hoàn thành và nhận 50 G một lần. Đã thử tải lại từ lúc xây đến lúc thả quân phản công. Làng cũ giữ tiến độ hiện tại.

- **Hướng dẫn phát triển làng sau phản công hoàn thành.** Theo dõi mua thợ thứ hai, Kho Vàng, Kho Dầu, huấn luyện và Nhà Chính cấp 2. Phần hỗ trợ Vàng và thưởng cuối chuỗi được cấp cùng giao dịch chuyển bước. Đã kiểm tra tiến độ, tải lại và gửi lại lệnh mua hoặc nâng cấp mà không cấp trùng.

- **Nhật ký và Xem lại PvP.** Nhật ký hiển thị cho hai phía. Xem lại dùng ảnh chụp chiến trường và lệnh đã lưu của trận kết thúc. Bản giải mã ARM64 có `ReplayMgr::sendReplayBattle`, `onGetReplayBattleInfo` và xử lý lệnh theo thời gian. Bản phát lại trong portal dùng bộ mô phỏng PvP hiện tại.

- **Trả thù đang chờ xác minh luật server gốc.** `LogTableViewCell::onRevenge` kiểm tra khả năng tấn công, có nhánh báo thiếu quân và xác nhận bỏ khiên. `ReplayMgr::sendRevenge(int)` gửi yêu cầu, còn `onGetBattleRevenge` có nhánh báo mục tiêu đang online, đang có khiên hoặc không tồn tại. XAPK chưa đủ để xác định cửa sổ thời gian, giới hạn lượt, phí, xử lý trả thù dây chuyền hoặc cách server gốc xác định online cho PvP. Chưa mở lệnh Trả thù.

- **Những luồng gốc còn thiếu cần đối chiếu riêng.** Client có chia sẻ trận vào chat bang (`L_SHARE_REPLAY`), thách đấu bang theo lời mời (`L_CHALLENGE_CLAN`), hai bộ cấu hình Đấu trường (`Arena.json`, `Arena2.json`), chiếm đảo bang và cầu cứu (`WorldMap.json`, `IslandMap.json`), sự kiện Đảo Tài Nguyên (`ResourcefulIsland.json`), và Uranium cá nhân/bang gắn với Đền thờ và kỹ năng bang (`Uranium.json`, `KingQueenBuilding.json`, `ClanSkill.json`). Ưu tiên xác minh Trả thù và quyền xem/chia sẻ replay trước, sau đó đối chiếu thách đấu bang và cặp tính năng đảo bang–Uranium. Luật ghép Đấu trường cần xác minh theo từng cấu hình.

- **Chat bang và chia sẻ trận PvP.** Có lưu tin nhắn và link replay trong bang, chống tạo tin trùng khi gửi lại cùng mã, giới hạn mở replay theo tư cách thành viên hiện tại. Cổng web có nút chia sẻ ở Nhật ký công thủ và nút xem lại ở Chat bang.
- **Danh mục mở rộng và đội hình Đấu trường 2.** API đọc cấu hình XAPK cho thách đấu, Arena/Arena2, đảo bang, Đảo Tài Nguyên và Uranium. Arena2 đã có lưu và chọn đội hình. ARM64 `ArenaArmyGUI2::onSave` kiểm tra sức chứa quân và nhà phép, còn `sendArena2SaveTeam` gửi hai danh sách quân/phép.
- **Điều kiện còn phải đối chiếu.** Thách đấu có bảng cược và hoàn Uranium nhưng mục đầu của `challengeBet` dùng khóa `1`, còn giao diện mô tả đội 5–50. Cần xác minh lịch, cách lấy biểu cược cho từng cỡ và giao dịch hoàn. Đấu trường cần xác minh ghép trận, vé và chốt mùa của từng phiên bản. Đảo bang cần xác minh cách server cấp đảo, chuyển chủ và hạch toán cầu cứu. Sự kiện Đảo Tài Nguyên cần xác minh lịch và chốt xếp hạng. Uranium cần xác minh cách chốt tuần, tỷ lệ tách cống hiến khi mua và quyền nâng kỹ năng bang trước khi mở giao dịch.
- **Số dư và chi phí công trình bằng Uranium.** Có số dư cá nhân/bang, sức chứa theo Đền Thờ đã hoàn thành, và giao dịch trừ đúng `uraniumRequired` khi nâng cấp. Bút toán cùng giao dịch với chi phí Dầu đen và việc thợ xây. Mua/cống hiến, nguồn thu đảo và nâng kỹ năng bang vẫn cần các quy tắc phía máy chủ đã nêu.

- **Cửa hàng theo nấc, cống hiến và cấp kỹ năng Uranium.** ARM64 `BuyUraniumGUI::updateValue` nhân lượng mua với `contributedRate` rồi chia 100, và `doBuy` nhân với `price` rồi gọi `CityMgr::useG`. `CityMgr::onGetBuyUranium` cộng đủ lượng mua vào tiền cá nhân. `UpgradeClanSkill::onButtonClick` trừ cùng trường tiền mà `GameDataMgr::getMoney("uranium")` đọc. `MyClanGUI::showClanSkill` mở từ Nhà Chính cấp 7, và `UpgradeClanSkill::initData` so cấp hiện tại với cấp bang. Đã nối giao dịch và giao diện theo phần xác minh. Chờ mốc tuần gốc, xử lý vượt giới hạn, gói/VIP, thay đổi bang và phạm vi áp hiệu ứng trong trận trước khi mở những hành vi đó.
