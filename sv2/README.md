# Tele Manager SV2 – bản gọn để tự quản lý nhóm

SV2 là bản **làm mới, gọn nhẹ** của Tele Manager. Nó nằm trong thư mục `sv2/` và để **nguyên bản chính**.
Hai bản **dùng chung database**: chung nhóm, thành viên, điểm, cảnh cáo, nhật ký, lệnh tự tạo và cài đặt nhóm.
Sửa ở bản nào thì bản kia cũng thấy ngay.

SV2 dành cho việc **tự quản lý nhóm của mình, không kinh doanh**. Mọi phần thương mại đã được bỏ, các chức năng giống nhau đã được gộp lại.

## Mở SV2

- Địa chỉ: `https://tenmien.com/sv2/`
- Đăng nhập bằng **tài khoản admin** của bản chính. SV2 chỉ cho admin vào.
- Nếu chưa cài bản chính, SV2 tự hiện trình cài đặt (SQLite hoặc MySQL).

## Chuyển bot sang SV2

Telegram chỉ cho **mỗi bot 1 webhook**, nên mỗi bot chỉ chạy ở một bản tại một thời điểm.

1. Vào **Thêm → Bot** rồi bấm **Chuyển sang SV2** ở bot muốn dùng. Bấm **Trả về bản chính** để quay lại bất cứ lúc nào.
   Dữ liệu dùng chung nên chuyển qua lại không mất gì.
2. **Đổi cron**: trong aaPanel → *Cron*, thay cron của bản chính bằng `sv2/cron.php`, chạy **mỗi 1 phút**.
   Lệnh và link cron có sẵn ở **Thêm → Hệ thống**. **Không chạy cả hai cron cùng lúc.**
   ```
   /www/server/php/83/bin/php /www/wwwroot/tenmien.com/sv2/cron.php
   ```
3. **Nginx**: chặn thư mục mã nguồn. `nginx.conf.example` đã có sẵn dòng này:
   ```
   location ~ ^/(data|app|sv2/app)/ { deny all; return 404; }
   ```

## Có gì trong SV2

**🏠 Tổng quan**
- Cảnh báo cần xử lý: bot chưa là admin, cron chưa chạy, yêu cầu chờ duyệt.
- Số liệu hôm nay, biểu đồ 7 ngày và hoạt động gần đây.

**👥 Nhóm** – mỗi nhóm có 5 tab:
- **Tổng quan**: các tính năng đang bật, gửi tin vào nhóm, đồng bộ, khoá thành viên mới khi bị raid.
- **Chat**: xem chat trực tiếp, trả lời, xoá tin, bấm vào tin để xử lý người gửi.
- **Thành viên**: tìm kiếm và lọc (cảnh cáo / cấm chat / bị cấm / admin / đã rời).
  Bấm vào một người để cảnh cáo, cấm chat, cộng/trừ điểm, đuổi, cấm, ghi chú hoặc xem lịch sử.
- **Cài đặt**: **mọi cài đặt trong 1 trang, lưu bằng 1 nút**, chia 7 mục gập:
  - Chào mừng & nội quy.
  - Bảo vệ người mới: captcha, chống raid kèm tự duyệt yêu cầu, lọc tên “admin / hỗ trợ” bắt cả kiểu lách, bắt buộc @username.
  - Lọc tin nhắn: link, chuyển tiếp, spam, từ cấm, khoá loại nội dung, điểm tối thiểu để gửi ảnh.
  - Cảnh cáo & xử phạt.
  - Điểm & điểm danh.
  - Đóng dấu ảnh chống copy (có xem trước).
  - Lệnh bot.
  - Kèm nút **chép cài đặt sang nhóm khác**.
- **Nhật ký**: nhật ký của riêng nhóm. Bấm vào một dòng để xem nội dung vi phạm.

**💬 Lệnh**
- Lệnh tự tạo và trả lời tự động. Ví dụ: gõ “giá” → bot gửi bảng giá.
- Hành động có thể dùng: trả lời, gửi, xoá, ghim, điểm, cảnh cáo, cấm chat, đuổi, cấm.
- Điều kiện: ai được dùng, điểm tối thiểu, thời gian chờ, tự xoá.
- Có danh sách lệnh có sẵn của bot.

**📣 Đăng tin hẹn giờ**
- Bot tự đăng tin, có thể kèm ảnh và nút link, lặp lại mỗi X phút hoặc vào giờ cố định hằng ngày.
- Tuỳ chọn: xoá tin lần trước, ghim tin, gửi im lặng.

**☰ Thêm**
- **Bot**: thêm bot, chuyển webhook giữa SV2 và bản chính.
- **Duyệt thành viên**: duyệt hoặc từ chối hàng loạt.
- **Nhắn riêng**: gửi tin riêng cho thành viên đã Start bot.
- **Nhật ký**.
- **Hệ thống**: địa chỉ web, cron, tài khoản admin, đổi mật khẩu.
- Giao diện sáng/tối.

### Lệnh trong nhóm

- Thành viên: `/help` `/rules` `/me` `/top` `/diemdanh` `/admins` `/id`, và gõ `@admin` để gọi quản trị viên.
- Admin: `/warn` `/unwarn` `/mute` `/unmute` `/kick` `/ban` `/unban` `/addpoints` `/del` `/pin` `/unpin` `/setrules` `/reload`.
  Reply tin của người cần xử lý, hoặc thêm @username / ID.

## Đã bỏ so với bản chính

| Bỏ | Lý do |
|---|---|
| Không gian / thuê bot (tenant), gói dịch vụ | Thương mại – tự quản lý nhóm không cần |
| Ví, nạp tiền ngân hàng, VIP, giftcode, đổi điểm, ân xá trả phí, quảng cáo, shop tag | Thương mại |
| Giao dịch trung gian (GDTG) | Thương mại |
| Tài khoản thành viên trên web, đăng nhập Telegram | Chỉ admin cần vào web |
| Cổng chat, bàn phím bot, yêu cầu gỡ cấm, học tập, cảm xúc | Ít dùng, trùng chức năng với lệnh tự tạo / duyệt tay |
| Tự cập nhật | Bản chính đã cập nhật cả thư mục `sv2/` |

Các lệnh tự tạo dùng hành động chỉ có ở bản chính (ví, VIP…) vẫn hiện trong danh sách với nhãn *Chỉ ở bản chính*.
SV2 bỏ qua chúng, không xoá.

## Cấu trúc

```
sv2/index.php     Giao diện (SPA)
sv2/api.php       API JSON
sv2/webhook.php   Nhận update Telegram (cùng secret với bản chính)
sv2/cron.php      Tác vụ mỗi phút: tin hẹn giờ, nhắn riêng, hết hạn captcha / cấm chat, xoá tin hẹn
sv2/app/          Mã PHP: DB, Tg, Store, Mod, Guard, Mark, Rules, Bot, Jobs, Api
sv2/assets/       CSS, JS, font đóng dấu
```

Bảng riêng của SV2 (tạo tự động): `sv2_posts`, `sv2_dm`, `sv2_dm_queue`.
