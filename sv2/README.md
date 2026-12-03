# Tele Manager SV2 – giao diện mới, đủ tính năng

SV2 là **giao diện mới** của Tele Manager, mở ở `https://tenmien.com/sv2/`.

- **Dùng chung tất cả với bản cũ:** bot, database, tài khoản đăng nhập, phân quyền và mọi tính năng. Đăng nhập ở bản nào thì bản kia cũng đã đăng nhập.
- **Bản cũ vẫn giữ nguyên.** Hai giao diện dùng song song được; mỗi trang có nút *Mở bản cũ*.
- **Không cần cài đặt hay đổi gì:** không đổi webhook, không đổi cron. Bot tiếp tục chạy như bình thường.

## Ai dùng được

| Vai trò | Thấy gì |
|---|---|
| **Admin web** | Toàn bộ: nhóm, thành viên, bot, bảo vệ nhóm, tương tác, quảng cáo, tiền & dịch vụ, tài khoản web, cho thuê (/admin), hệ thống |
| **Quản trị viên nhóm** | Nhóm mình quản lý, thành viên, lệnh, nhật ký, nhắn riêng (theo quyền admin web cấp) |
| **Khách thuê** | Bot & nhóm của mình, gói thuê, thanh toán / VIP / đổi điểm / mã quà cho nhóm mình |
| **Thành viên** | Đăng nhập bằng tài khoản hoặc Telegram. Xem điểm, điểm danh, xếp hạng, ví & nạp tiền, ân xá, mua tag, đổi điểm, VIP, mã quà, nhật ký của mình |

## Bố cục mới

- **Thanh bên (máy tính) và trang "Tính năng" (điện thoại)** chia theo nhóm chức năng: *Quản lý · Bảo vệ nhóm · Tương tác · Tiền & dịch vụ · Hệ thống · Của tôi*.
  - Trang Tính năng xếp mọi mục thành ô thẻ, mỗi ô có mô tả ngắn.
  - Có ô **tìm tính năng** ở đầu trang.
- **Tổng quan** có thêm khu *Lối tắt* tới các tính năng hay dùng.
- **Thành viên** (mới):
  - Tìm theo tên, @username hoặc ID trên **tất cả các nhóm** mình quản lý.
  - Lọc: bị cảnh cáo, cấm chat, bị cấm, admin, đã rời. Sắp xếp theo hoạt động, điểm, số tin, ngày vào, cảnh cáo.
- **Hồ sơ thành viên chi tiết hơn:**
  - Như trước: điểm, hạng, tin nhắn, cảnh cáo, xử lý nhanh, ghi chú, tag.
  - Thêm: tài khoản web, số dư ví, VIP còn hạn, điểm danh (tổng lần, chuỗi ngày), tiến độ học tập, đã Start bot chưa (nhắn riêng được không), thống kê số lần bị cảnh cáo / cấm chat / đuổi / cấm / xoá tin.
- Màu sắc mới, chế độ sáng / tối, tối ưu cho điện thoại.

## Tính năng có trong SV2

- **Quản lý:** nhóm (chat trực tiếp, thành viên, cài đặt, tính năng, lệnh, gửi tin, nhật ký), thành viên trên mọi nhóm, bot, nhật ký, nhắn riêng hàng loạt.
- **Bảo vệ nhóm:** captcha, chống raid & duyệt yêu cầu tham gia, cấm tên chứa từ cấm, đóng dấu ảnh.
- **Tương tác:** lệnh tự tạo & trả lời tự động, **bàn phím bot**, **học tập**, điểm danh, **tag thành viên** (tag theo điểm, bán tag), **quảng cáo** (tin ghim xoay vòng, đăng theo lịch).
- **Tiền & dịch vụ:** **nạp tiền** qua ngân hàng, **ân xá**, **VIP**, **đổi điểm**, mã quà tặng.
- **Hệ thống:** tài khoản web & phân quyền, **cho thuê (/admin)**, hệ thống & cập nhật.

## Đã bỏ khỏi SV2

Giao dịch trung gian (GDTG), điều kiện chat giữa các nhóm, xin / duyệt mở band.

Chúng **chỉ bị ẩn khỏi giao diện SV2**. Nếu đang bật, bot vẫn chạy chúng, và vẫn quản lý được ở bản cũ.

## Kỹ thuật

```
sv2/index.php       Trang giao diện (đọc tên web từ cấu hình chung)
sv2/assets/app.js   Giao diện, gọi API chung ../api.php
sv2/assets/app.css  Giao diện mới
sv2/webhook.php     Chuyển tiếp tới ../webhook.php (giữ cho bot đã từng đặt webhook về SV2)
sv2/cron.php        Chuyển tiếp tới ../cron.php (giữ cho cron đã từng trỏ về SV2)
```

- **Nếu trước đây đã chuyển bot hoặc cron sang SV2:** không cần sửa gì, vì hai file trên chuyển tiếp sang bộ xử lý chung. Muốn gọn thì đặt lại webhook ở trang Bot và trả cron về `cron.php`.
- **Bảng `sv2_posts`, `sv2_dm`, `sv2_dm_queue`** từ bản SV2 trước giờ không dùng nữa. Đăng tin theo lịch nay nằm ở *Quảng cáo*, nhắn riêng nằm ở *Nhắn riêng*.
