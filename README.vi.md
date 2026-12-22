# OPC MCP Tools (kết nối AI)

[English](README.md) · **Tiếng Việt**

Extension cho OpenCart 3.0.x, biến shop thành **máy chủ MCP** để trợ lý AI (Claude, Claude Code và các MCP client khác) làm việc với shop qua HTTPS. Chạy ngay trong OpenCart, không cần SSH, MySQL từ xa hay mở thêm cổng.

- Test đạt trên OpenCart 3.0.3.9 và 3.0.5.1 với PHP 8.3. **Chưa hỗ trợ OpenCart 4** (sẽ làm sau).
- Endpoint: `https://<shop>/index.php?route=extension/opc_mcp_tools/server`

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
- **Tools:** bật/tắt nhóm công cụ (nhóm **Code** mặc định tắt).
- **Code:** duyệt modification do AI soạn, bật hoặc tắt.
- **Activity:** nhật ký.
- **Security:** key trong URL, danh sách IP, Cloudflare, ghi log.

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

Công cụ ghi chỉ dùng được với key **Read + write**, có `dry_run` và được ghi nhật ký kèm dữ liệu trước khi sửa. Không có công cụ đổi trạng thái đơn hàng, ghi SQL tùy ý, ghi thẳng vào file hay sửa cấu hình.

**Sửa code bằng OCMOD:** AI soạn modification, anh đọc và bật ở MCP Tools > Code, rồi bấm Refresh ở Extensions > Modifications. Muốn hoàn tác thì tắt và Refresh lại. Bước kiểm tra chỉ bắt lỗi cú pháp, không bắt lỗi logic hay mã độc, nên hãy đọc kỹ và thử trên staging trước. File code của extension bên thứ ba có thể chứa API secret, key nào cũng đọc được khi nhóm Code đang bật.

**SKU và model:** mặc định đổi model không đổi SKU. Nếu shop luôn dùng model làm SKU, bật *Keep SKU equal to model* trong cài đặt module (nâng cấp từ 1.0.0 mà đang dựa vào hành vi cũ thì nhớ bật).

Chi tiết kỹ thuật, bảo mật, xử lý sự cố và cách chạy test: xem [README.md](README.md).

## Lịch sử phiên bản

| Phiên bản | Thay đổi |
|---|---|
| 1.3.3 | Check now, Update, Restore chạy nền, có biểu tượng đang tải. Ô URL rộng hơn. Cài mới thì endpoint bật sẵn (vẫn cần key). Trang Connection có tab riêng cho từng AI client (Claude web và desktop, Claude Code, Codex, ChatGPT, Cursor, VS Code, khác) với đúng các bước và key điền sẵn. |
| 1.3.2 | Giao diện quản trị rộng toàn màn hình; menu MCP Tools được tô sáng đúng. |
| 1.3.1 | Làm lại giao diện quản trị. |
| 1.3.0 | Nhóm Code (mặc định tắt): đọc/tìm code, soạn OCMOD chờ duyệt; trang Code. |
| 1.2.0 | Menu MCP Tools, bật/tắt nhóm công cụ, cập nhật một nút có ký và khôi phục. |
| 1.1.0 | "SKU = model" thành tùy chọn, mặc định tắt. Bản đầu tiên trong repo, có workflow phát hành. |
| 1.0.0 | Bản đầu: 29 công cụ, API key, nhật ký. |
