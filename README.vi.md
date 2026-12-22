<p align="center">
  <img src="docs/images/banner.svg" alt="OpenCart MCP Tools" width="100%">
</p>

<h3 align="center">Biến cửa hàng OpenCart thành máy chủ MCP cho AI</h3>

<p align="center"><a href="README.md">English</a> · <b>Tiếng Việt</b></p>

<p align="center">
  <a href="https://github.com/haitruonginfotech/opc-mcp-tools/releases"><img alt="Release" src="https://img.shields.io/github/v/release/haitruonginfotech/opc-mcp-tools?color=0f766e"></a>
  <img alt="OpenCart" src="https://img.shields.io/badge/OpenCart-3.0.x-23a1d1">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-7.0%20to%208.3-777bb4">
  <img alt="MCP" src="https://img.shields.io/badge/MCP-Streamable%20HTTP-0f766e">
</p>

Extension cho OpenCart 3.0.x, biến shop thành **máy chủ MCP** để trợ lý AI (Claude, Claude Code và các MCP client khác) làm việc với shop qua HTTPS. Chạy ngay trong OpenCart, không cần SSH, MySQL từ xa hay mở thêm cổng.

- Test đạt trên OpenCart 3.0.3.9 và 3.0.5.1 với PHP 8.3. **Chưa hỗ trợ OpenCart 4** (sẽ làm sau).
- Endpoint: `https://<shop>/index.php?route=extension/opc_mcp_tools/server`

## Hình ảnh

**Kết nối: API key và hướng dẫn riêng cho từng ứng dụng AI**

![Connection](docs/images/connection.png)

**Công cụ: chọn nhóm công cụ AI được dùng**

![Tools](docs/images/tools.png)

**Audit Check: tìm thay đổi database không do admin hay MCP thực hiện**

![Audit check](docs/images/audit-check.png)

**Audit: mọi thao tác admin và thay đổi database, có giá trị trước và sau**

![Admin actions](docs/images/audit-admin.png)

![Database changes](docs/images/audit-database.png)

**Cài đặt Audit: hook, trigger và trình giám sát file**

![Audit setup](docs/images/audit-setup.png)

**Cập nhật: bản phát hành GitHub có chữ ký, kèm changelog**

![Updates](docs/images/updates.png)

**Minh họa: trợ lý AI truy vết một thay đổi đáng ngờ qua MCP**

![Chat](docs/images/chat.png)

> Ảnh chụp dùng dữ liệu mẫu từ shop thử nghiệm.

## Cài đặt (thử trên staging trước)

1. Tải `opc-mcp-tools-X.Y.Z.ocmod.zip` ở trang Releases (hoặc chạy `python build.py`).
2. Admin → **Extensions → Installer** → upload file zip.
3. **Extensions → Extensions → Modules** → *OPC MCP Tools* → **Install**, rồi **Edit** → Status **Enabled** → Save.
4. Tab **API keys** → tạo key, nên bắt đầu bằng **Read only**. Key chỉ hiện một lần.

## Kết nối

- **Claude (web hoặc desktop):** Settings → Connectors → Add custom connector, URL `https://<shop>/index.php?route=extension/opc_mcp_tools/server&key=<KEY>`, để trống phần OAuth.
- **Claude Code:**

```
claude mcp add --transport http mystore "https://<shop>/index.php?route=extension/opc_mcp_tools/server" --header "Authorization: Bearer <KEY>"
```

## Menu quản trị

Module thêm mục **MCP Tools** ở menu trái (nâng cấp từ 1.1.0: mở module một lần ở Extensions > Modules để menu xuất hiện).

- **Connection:** trạng thái, API key, hướng dẫn kết nối, cập nhật.
- **Tools:** bật/tắt nhóm công cụ (nhóm **Code** và **Audit** mặc định tắt).
- **Code:** duyệt modification do AI soạn, bật hoặc tắt.
- **Activity:** nhật ký request của endpoint MCP.
- **Audit:** ai đã làm gì (admin, database, file), xem phần [Audit](#audit-ai-đã-làm-gì).
- **Security:** key trong URL, danh sách IP, Cloudflare, ghi log.
- **Updates:** phiên bản hiện tại và mới nhất, danh sách các bản phát hành với ghi chú lấy từ `CHANGELOG.md`, và nút cài hoặc quay lại bất kỳ phiên bản nào.

## Cập nhật

Trang Connection hỏi GitHub bản mới tối đa một lần mỗi ngày khi được mở. Admin bấm một nút để cập nhật; không tự cài ngầm. Chỉ cài file zip đã ký đúng khóa của dự án, file cũ được sao lưu và có nút khôi phục. Nếu hosting không cho ghi file thì upload zip bằng Extension Installer.

## Công cụ

| Nhóm | Đọc | Ghi |
|---|---|---|
| Hệ thống | thông tin shop, cấu hình (ẩn bí mật), extension, modification, bảng, SELECT, log | xóa cache |
| Danh mục hàng | tìm và xem sản phẩm, tồn kho, danh mục | sửa sản phẩm, sửa danh mục |
| Bán hàng | dashboard, đơn hàng, khách hàng, báo cáo doanh số, coupon | không có |
| Nội dung | SEO URL, trang thông tin | thêm/sửa SEO URL, sửa trang thông tin |
| Code (mặc định tắt) | liệt kê, tìm, đọc code | soạn modification OCMOD (lưu ở trạng thái tắt) |
| Audit (mặc định tắt) | kiểm tra, thao tác admin, thay đổi database, báo cáo file monitor | không có |

Công cụ ghi chỉ dùng được với key **Read + write**, có `dry_run` và được ghi nhật ký kèm dữ liệu trước khi sửa. Không có công cụ đổi trạng thái đơn hàng, ghi SQL tùy ý, ghi thẳng vào file hay sửa cấu hình.

**Sửa code bằng OCMOD:** AI soạn modification, anh đọc và bật ở MCP Tools > Code, rồi bấm Refresh ở Extensions > Modifications. Muốn hoàn tác thì tắt và Refresh lại. Bước kiểm tra chỉ bắt lỗi cú pháp, không bắt lỗi logic hay mã độc, nên hãy đọc kỹ và thử trên staging trước. File code của extension bên thứ ba có thể chứa API secret, key nào cũng đọc được khi nhóm Code đang bật.

**SKU và model:** mặc định đổi model không đổi SKU. Nếu shop luôn dùng model làm SKU, bật *Keep SKU equal to model* trong cài đặt module (nâng cấp từ 1.0.0 mà đang dựa vào hành vi cũ thì nhớ bật).

## Audit: ai đã làm gì

Tùy chọn, mặc định tắt. **MCP Tools > Audit** trả lời câu hỏi "ai đã làm việc này?" khi site bị hack hoặc bị sửa. Gồm ba lớp:

1. **Thao tác trong admin** (47 event hook của OpenCart, không sửa file lõi): cấu hình, extension, OCMOD, user, API, layout, upload file và đăng nhập, kèm user, IP, thời gian. Giá trị bí mật không được lưu, chỉ lưu hash và độ dài. Thao tác rủi ro (extension hoặc user mới, code trong cấu hình, đăng nhập từ IP lạ) được gắn cờ và có thể gửi mail (có giới hạn tần suất).
2. **Trigger database** (39 trigger `AFTER` trên 14 bảng nhạy cảm, tên `opcaud_*`): ghi mọi thay đổi dù do ai làm: admin, MCP, script hay phpMyAdmin. Mỗi dòng lưu user database, connection và *actor*: `admin:<user>@<ip>`, `mcp:key#<id> <tên>`, hoặc để trống nếu thay đổi đến từ ngoài admin và MCP. Trigger không bao giờ chặn thay đổi. Cần quyền `TRIGGER` (đôi khi thêm `log_bin_trust_function_creators` nếu server bật binary log: lỗi 1419); trang sẽ giải thích nếu cài lỗi. Nhóm cấu hình của chính module này không bị ghi.
3. **Kiểm tra**: tab Check liệt kê thay đổi database không có thao tác admin hoặc MCP tương ứng, script bị chèn vào cấu hình và nội dung, thao tác admin bị gắn cờ, đăng nhập sai nhiều lần. `system/library/opcmcp/monitor.php` là công cụ chạy cron (chỉ dòng lệnh: `baseline`, `check`, `dbcheck`, `run`): so sánh file code với baseline, tìm shell trong `image/` và script bị chèn, chỉ gửi mail khi kết quả đổi. Baseline nằm trong `storage/`, ngoài web root; truy cập qua web trả 404.

   Tab **Setup** đoán panel hosting (cPanel, Hostinger hPanel, Plesk, DirectAdmin hoặc SSH thuần) và đưa sẵn đường dẫn PHP, lịch chạy, lệnh cron kèm nút Copy. Mỗi lần `run` monitor ghi một dấu hiệu hoạt động, nên trang hiện **Running**, hoặc cảnh báo ở mọi tab Audit khi chưa thêm cron hoặc cron đã ngừng chạy.

Nhóm công cụ **Audit** (tùy chọn) cho AI quyền chỉ đọc: `audit_verify`, `audit_admin_actions`, `audit_db_changes`, `audit_file_changes`. Bảng audit không đọc được bằng `run_select_query`. Mỗi phát hiện chỉ là manh mối, không phải bằng chứng: lần deploy hay SQL của chính anh cũng sẽ hiện ra.

Chi tiết kỹ thuật, bảo mật, xử lý sự cố và cách chạy test: xem [README.md](README.md).

## Lịch sử phiên bản

| Phiên bản | Thay đổi |
|---|---|
| 1.4.2 | Trang Updates: mục Version có danh sách release và nút Rollback về bất kỳ phiên bản nào, mục Changelog đọc từ `CHANGELOG.md`. Banner mới. |
| 1.4.1 | File monitor: nút Copy, trạng thái cron kèm cảnh báo khi chưa cài hoặc đã ngừng, nhận diện panel hosting (cPanel, hPanel, Plesk, DirectAdmin) với đường dẫn PHP đúng. Banner và ảnh chụp mới cho README. |
| 1.4.0 | Audit: hook thao tác admin, trigger database gắn nhãn MCP key, kiểm tra toàn vẹn, file monitor chạy cron, nhóm công cụ Audit chỉ đọc (tùy chọn). |
| 1.3.3 | Check now, Update, Restore chạy nền, có biểu tượng đang tải. Ô URL rộng hơn. Cài mới thì endpoint bật sẵn (vẫn cần key). |
| 1.3.2 | Giao diện quản trị rộng toàn màn hình; menu MCP Tools được tô sáng đúng. |
| 1.3.1 | Làm lại giao diện quản trị. |
| 1.3.0 | Nhóm Code (mặc định tắt): đọc/tìm code, soạn OCMOD chờ duyệt; trang Code. |
| 1.2.0 | Menu MCP Tools, bật/tắt nhóm công cụ, cập nhật một nút có ký và khôi phục. |
| 1.1.0 | "SKU = model" thành tùy chọn, mặc định tắt. Bản đầu tiên trong repo, có workflow phát hành. |
| 1.0.0 | Bản đầu: 29 công cụ, API key, nhật ký. |
