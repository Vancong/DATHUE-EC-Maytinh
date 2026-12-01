# 14. TÀI LIỆU ĐẶC TẢ NGHIỆP VỤ: AI DỰ BÁO NHU CẦU & ĐỀ XUẤT NHẬP KHO

Tài liệu này giải thích trọn vẹn **bức tranh nghiệp vụ kinh doanh (Business Logic & Workflow)** của phân hệ **AI Dự Báo Nhu Cầu Bán Hàng & Đề Xuất Nhập Kho** tại **TechStore** bằng ngôn ngữ trực quan, kèm ví dụ số liệu thực tế và bộ câu hỏi bảo vệ đồ án.

*(Để xem chi tiết công thức toán học của thuật toán hoặc mã nguồn API, vui lòng kết hợp đọc thêm [10_AI_DEMAND_FORECASTING.md](10_AI_DEMAND_FORECASTING.md) và [11_AI_MODEL_EVALUATION.md](11_AI_MODEL_EVALUATION.md)).*

---

## 1. Tại Sao TechStore Cần Nghiệp Vụ AI Dự Báo? (Bài Toán Thực Tế)

Trước khi có mô-đun AI, TechStore quản lý cảnh báo kho bằng ngưỡng tĩnh `min_stock` (mặc định `min_stock = 5` chiếc cho mọi sản phẩm). Cách truyền thống này bộc lộ **2 lỗ hổng lớn trong thực tế bán lẻ máy tính & Gaming Gear**:

### Tình huống 1: Tồn kho nhìn tưởng nhiều nhưng thực chất sắp đứt hàng!
- **Ví dụ thực tế:** Tai nghe `SteelSeries Arctis Nova Pro` (`GEAR-STEEL-NOVAPRO`) đang còn tồn **`14` chiếc** trong kho.
- **Hệ thống cũ (`min_stock = 5`):** Báo màu xanh *"Đầy đủ"* vì `14 > 5`, Admin chủ quan không nhập hàng.
- **Thực tế kinh doanh:** Mặt hàng này đang vào mùa cao điểm, bán trung bình **`~4.7` chiếc/ngày** (`~33` chiếc/tuần), trong khi nhà phân phối cần **`5` ngày (Lead Time)** mới giao lô hàng mới tới kho. Nghĩa là chỉ sau **3 ngày** kho sẽ sạch bóng hàng và cửa hàng mất trắng doanh thu trong 2 ngày chờ hàng về!
- **AI giải quyết:** Phát hiện `14 chiếc < Nhu cầu trong 5 ngày chờ hàng (23.4 chiếc)` → Bắn cảnh báo đỏ **`CRITICAL`** ngay lập tức và đề xuất nhập bù **`+31` chiếc**.

### Tình huống 2: Tồn kho vượt ngưỡng an toàn nhưng thực chất đang giam vốn hàng tỷ đồng!
- **Ví dụ thực tế:** Siêu phẩm `Apple MacBook Pro 16 inch M3 Max` (`MBP-16-M3MAX`, giá ~85 triệu VNĐ) đang tồn **`31` chiếc** (~2.6 tỷ đồng tiền vốn).
- **Hệ thống cũ:** Không hề cảnh báo vì chỉ bắt hàng sắp hết, không biết hàng nào đang ế.
- **Thực tế kinh doanh:** Dòng máy kén khách này chỉ bán được khoảng **`~1.8` chiếc/tuần** (`~7.5` chiếc/tháng). Với `31` chiếc hiện tại, phải mất **hơn 4 tháng (> 120 ngày)** mới bán hết, đối mặt nguy cơ rớt giá khi Apple ra chip mới.
- **AI giải quyết:** Tính ra số ngày tiêu thụ dự kiến vượt xa ngưỡng `75` ngày → Gắn nhãn **`OVERSTOCK (Tồn kho dư thừa)`**, khuyến nghị **nhập `0` chiếc** và gợi ý Admin tung mã giảm giá Coupon để giải phóng vốn.

---

## 2. Luồng Nghiệp Vụ Tổng Thể (End-to-End Business Workflow)

```mermaid
flowchart LR
    A["1. Bán hàng thực tế\n(Đơn hàng chuyển sang\ntrạng thái DELIVERED)"] --> B["2. Chuẩn hóa dữ liệu ngày\n(Gộp số lượng bán theo ngày,\nngày không bán = 0 chiếc)"]
    B --> C["3. Huấn luyện AI (XGBoost)\n(Học xu hướng, thứ cuối tuần,\nkhuyến mãi, mức giá)"]
    C --> D["4. Dự báo 7N & 30N\n(Ước tính lượng bán từng ngày\ncho từng mã SKU)"]
    D --> E["5. Tính khuyến nghị kho\n(Đối chiếu Tồn kho hiện tại,\nLead Time & Safety Stock)"]
    E --> F["6. Admin ra quyết định\n(Xem lý do cảnh báo & chủ động\nnhập kho từ Nhà cung cấp)"]
```

---

## 3. Sáu Quy Tắc Nghiệp Vụ Cốt Lõi (Business Rules)

### Quy tắc 1: Chỉ ghi nhận "Nhu cầu thực tế" từ đơn hàng đã giao thành công (`delivered`)
Đồng bộ tuyệt đối với quy tắc cộng `sold_quantity` trong `OrderService`:
- **ĐƯỢC TÍNH:** Đơn hàng có `order_status = 'delivered'` và chưa bị xóa mềm (`deleted_at IS NULL`).
- **KHÔNG ĐƯỢC TÍNH:**
  - `pending`, `confirmed`, `processing`, `shipping`: Đơn đang đi đường, khách vẫn có khả năng hủy hoặc bom hàng.
  - `cancelled`, `failed_delivery`: Đơn thất bại, không phản ánh sức mua hoàn tất thực sự.
- Mỗi đơn hàng chỉ được tổng hợp một lần duy nhất theo mã sản phẩm và ngày đặt đơn.

### Quy tắc 2: Ngày không bán được hàng $\neq$ Ngày bị mất dữ liệu
- Trong bán lẻ Laptop/PC giá cao, việc 1 ngày không bán được chiếc PC 110 triệu nào là **hoàn toàn bình thường**.
- Nếu bỏ qua những ngày đó, AI sẽ tưởng ngày nào mở cửa cũng bán được ít nhất 1 chiếc (gây dự báo vống gấp nhiều lần).
- Do đó, với mọi sản phẩm đang mở bán (`is_active = 1`), những ngày không có đơn `delivered` đều được điền tường minh **`quantity_sold = 0`**, còn mức giá ngày hôm đó được kế thừa từ ngày liền trước (`forward-fill`).

### Quy tắc 3: Học trực tiếp 100% từ dữ liệu đơn hàng thực tế trong MySQL (`real_orders`)
- Toàn bộ quá trình huấn luyện và dự báo truy vấn trực tiếp từ hai bảng nghiệp vụ chính **`orders`** và **`order_items`** (với điều kiện `order_status = 'delivered'`).
- Khi cài đặt mới bằng `php artisan migrate --seed`, seeder `HistoricalOrderSeeder` khởi tạo đầy đủ lịch sử đơn hàng hoàn tất liên tục 180 ngày (`~2.985` đơn `delivered`, `~4.111` dòng sản phẩm) khớp đồng bộ 100% với cột `products.sold_quantity`.
- Nếu cơ sở dữ liệu trống chưa đủ tối thiểu 21 ngày lịch sử bán hàng, AI Service sẽ trả về trạng thái `Không đủ dữ liệu (insufficient_data)` trung thực thay vì tự sinh số liệu ảo.

### Quy tắc 4: Cơ chế bảo vệ cho "Sản phẩm mới lên kệ" (`Cold-Start`)
- Khi Admin vừa thêm một mẫu Laptop mới hôm qua (chưa đủ 7 ngày lịch sử bán hàng), mô hình không thể lấy dữ liệu 7 ngày hay 30 ngày trước.
- Thay vì báo lỗi hoặc đoán bừa, hệ thống kích hoạt chế độ **`Cold-Start Fallback`**: ước lượng mức cầu thận trọng dựa trên sức mua trung bình của cùng danh mục sản phẩm và phân khúc giá, đồng thời gắn nhãn cảnh báo `Cold-start` trên bảng dự báo để Admin lưu ý.

### Quy tắc 5: Con người nắm quyền quyết định cuối cùng (`Human-in-the-Loop`)
- **AI tuyệt đối KHÔNG tự động cộng tồn kho (`products.stock_quantity`) và KHÔNG tự tạo bản ghi nhập hàng (`product_stock_imports`).**
- Lý do nghiệp vụ: Quyết định nhập hàng ngoài thực tế còn phụ thuộc vào hạn mức công nợ với nhà cung cấp, diện tích kho, hay việc hãng sắp ngừng sản xuất mẫu cũ.
- AI đóng vai trò **Cố vấn ra quyết định (Decision Support System)**: tính sẵn con số đề xuất, giải thích rõ lý do và cung cấp nút tắt chuyển sang màn hình **Quản Lý Tồn Kho** để Admin tự chọn Nhà cung cấp và bấm xác nhận nhập.

### Quy tắc 6: Cô lập lỗi – AI gặp sự cố không làm gián đoạn bán hàng
- Dịch vụ AI chạy độc lập ở tiến trình Python riêng (`cổng 8001`).
- Nếu server AI bảo trì, quá tải (timeout) hoặc tắt nguồn: trang Admin AI hiển thị thông báo `Offline` lịch sự, trong khi **toàn bộ khách hàng ngoài Website vẫn xem sản phẩm, thêm giỏ hàng và đặt đơn COD bình thường 100%**.

---

## 4. Nghiệp Vụ Tính Toán Đề Xuất Nhập Kho (Giải Thích Bằng Ví Dụ Số Thực Tế)

### 4.1. Ý nghĩa các khái niệm trong công thức kho
1. **Chu kỳ bao phủ ($H$):** Khoảng thời gian Admin muốn chuẩn bị hàng (`7 ngày` ngắn hạn hoặc `30 ngày` kế hoạch tháng).
2. **Nhu cầu dự báo ($\hat{D}_H$) & Trung bình ngày ($\bar{d}$):** Tổng số chiếc AI dự báo bán ra trong $H$ ngày, và mức bán bình quân 1 ngày ($\bar{d} = \hat{D}_H / H$).
3. **Thời gian chờ hàng (`Lead Time` = $L$, mặc định `5` ngày):** Khoảng thời gian từ lúc gọi đặt nhà cung cấp đến khi hàng thực sự nằm lên kệ kho TechStore. *(Do bảng `suppliers` hiện chưa lưu thời gian giao riêng từng nhà cung cấp, đây là thông số giả định mặc định mà Admin có thể chỉnh sửa trực tiếp trên giao diện).*
4. **Tồn kho an toàn (`Safety Stock`):** Lượng hàng đệm dự phòng trường hợp khách mua đột biến hoặc nhà xe giao trễ (tính theo độ biến động sức mua và tối thiểu bằng `2` ngày bán trung bình; nếu dự báo bán = 0 thì `Safety Stock = 0`).
5. **Điểm đặt hàng lại (`Reorder Point – ROP`):**
   $$\text{ROP} = \lceil \bar{d} \times L + \text{Safety Stock} \rceil$$
   *Ý nghĩa:* Hễ tồn kho chạm hoặc tụt xuống dưới mức `ROP`, Admin phải lo đặt hàng ngay để kịp có hàng trước khi kho chạm đáy!
6. **Tồn kho mục tiêu (`Target Stock`) & Số lượng đề xuất nhập:**
   $$\text{Target Stock} = \lceil \max(\hat{D}_H,\; \bar{d} \times L) + \text{Safety Stock} \rceil$$
   $$\text{Đề xuất nhập} = \max(0,\; \text{Target Stock} - \text{Tồn hiện tại})$$
   *(Lưu ý quan trọng: `Safety Stock` chỉ được cộng đúng **1 lần duy nhất**, tránh lỗi cộng trùng vừa trong ROP vừa trong nhu cầu kỳ tới).*

---

### 4.2. Ba ví dụ tính nhẩm thực tế tại TechStore (Chu kỳ 7 ngày, Lead Time = 5 ngày)

| Chỉ tiêu | Ví dụ 1: Tai nghe SteelSeries (`GEAR-STEEL-NOVAPRO`) | Ví dụ 2: Màn hình ROG OLED (`MON-ROG-OLED27`) | Ví dụ 3: MacBook Pro 16 M3 Max (`MBP-16-M3MAX`) |
|:---|:---|:---|:---|
| **Tồn kho hiện tại** | **14 chiếc** | **12 chiếc** | **31 chiếc** |
| **Dự báo bán 7 ngày tới ($\hat{D}_7$)** | **32.7 chiếc** (~`4.67` chiếc/ngày) | **16.7 chiếc** (~`2.38` chiếc/ngày) | **1.8 chiếc** (~`0.26` chiếc/ngày) |
| **Nhu cầu trong 5 ngày chờ hàng ($\bar{d} \times 5$)** | `4.67 × 5 =` **23.4 chiếc** | `2.38 × 5 =` **11.9 chiếc** | `0.26 × 5 =` **1.3 chiếc** |
| **Tồn kho an toàn (`Safety Stock`)** | **12 chiếc** | **7 chiếc** | **3 chiếc** |
| **Điểm đặt hàng lại (`ROP`)** | `⌈23.4 + 12⌉ =` **36 chiếc** | `⌈11.9 + 7⌉ =` **19 chiếc** | `⌈1.3 + 3⌉ =` **5 chiếc** |
| **Tồn kho mục tiêu 7 ngày (`Target Stock`)** | `⌈32.7 + 12⌉ =` **45 chiếc** | `⌈16.7 + 7⌉ =` **24 chiếc** | `⌈1.8 + 3⌉ =` **5 chiếc** |
| **Số ngày đủ bán (`Days of Supply`)** | `14 / 4.67 ≈` **3.0 ngày** (< 5 ngày chờ hàng!) | `12 / 2.38 ≈` **5.0 ngày** | `31 / 0.26 ≈` **120 ngày** (> 75 ngày!) |
| **Phân loại Cảnh báo** | 🔴 **`CRITICAL`** (Hết hàng trước khi lô mới kịp về) | 🟠 **`WARNING`** (Đủ cầm cự 5 ngày chờ nhưng thiếu cho cả tuần & hụt Safety Stock) | 🟣 **`OVERSTOCK`** (Tồn kho quá lớn so với tốc độ bán) |
| **Số lượng AI đề xuất nhập** | `45 - 14 =` **`+31 chiếc`** | `24 - 12 =` **`+12 chiếc`** | `max(0, 5 - 31) =` **`0 chiếc`** |

---

## 5. Quy Trình Sử Dụng Dành Cho Quản Trị Viên (SOP Vận Hành)

1. **Đầu mỗi tuần (hoặc sau các đợt Sale lớn) – Tại trang `AI Dashboard` (`/admin/ai`):**
   - Kiểm tra trạng thái Model (`Model sẵn sàng`). Bấm **Huấn Luyện Ngay** để mô hình XGBoost cập nhật dữ liệu bán hàng mới nhất vừa phát sinh.
   - Xem nhanh thẻ **Nguy Cơ Thiếu Hàng** và **Tồn Kho Dư Thừa** ở chu kỳ `7 Ngày` (tác nghiệp tuần) và `30 Ngày` (kế hoạch nhập tháng).
2. **Khi chuẩn bị làm việc với Nhà cung cấp – Tại trang `Đề Xuất Nhập Kho` (`/admin/ai/recommendations`):**
   - Nếu nhà cung cấp báo giao hàng chậm hơn bình thường (ví dụ nghỉ lễ mất `8` ngày thay vì `5` ngày), cập nhật ô **Lead time (ngày) = 8** và bấm **Lưu Giả Định**.
   - Lọc riêng nhóm **`CRITICAL`** và **`WARNING`** để ưu tiên đặt hàng trước.
   - Bấm nút **Đi tới Nhập Kho** trên từng sản phẩm → Hệ thống mở đúng mã SKU đó tại trang Quản lý Tồn kho để Admin chọn Nhà cung cấp (FPT Synnex / Digiworld) và nhập số lượng thực tế nhận về.
3. **Khi muốn soi kỹ một mã sản phẩm chủ lực – Tại trang `Dự Báo Chi Tiết` (`/admin/ai/forecast`):**
   - Chọn sản phẩm để xem biểu đồ đường **30 ngày lịch sử bán thực tế nối tiếp 7/30 ngày dự báo**, quan sát nhịp tăng cuối tuần và bấm **Lưu Lịch Sử Dự Báo** để lưu mốc đối chiếu.
4. **Định kỳ kiểm tra chất lượng AI – Tại trang `Đánh Giá Mô Hình` (`/admin/ai/evaluation`):**
   - Đối chiếu xem sai số `MAE` của XGBoost có thấp hơn phương pháp tính trung bình 7 ngày (`Baseline MA-7`) hay không, và xem mặt hàng nào có sai số cao để điều chỉnh chiến lược giá/khuyến mãi.

---

## 6. Cẩm Nang Hỏi – Đáp Phản Biện Đồ Án (Q&A Hội Đồng)

**Câu 1: Tại sao đồ án dùng XGBoost mà không dùng trung bình cộng 7 ngày hoặc gọi ChatGPT API?**
- *Trả lời:* Trung bình cộng 7 ngày (`MA-7`) cho ra một đường phẳng, không phân biệt được Thứ Bảy/Chủ Nhật bán cao hơn ngày thường và không hiểu tác động của giảm giá khuyến mãi (thực tế trên tập Test, XGBoost đạt `MAE = 1.3522`, tốt hơn `MA-7 = 1.4254` và `Lag-7 = 1.6653`). Còn gọi ChatGPT/LLM API vừa tốn chi phí cho mỗi lần dự báo, phụ thuộc mạng ngoài, vừa không phải mô hình toán học chuyên biệt được huấn luyện có kiểm chứng sai số định lượng trên dữ liệu nội bộ của cửa hàng.

**Câu 2: Tại sao không viết thuật toán AI thẳng bằng PHP trong Laravel mà tách sang Python FastAPI?**
- *Trả lời:* Hệ sinh thái chuẩn công nghiệp của Machine Learning (`XGBoost`, `Scikit-learn`, `Pandas`, `NumPy`) nằm trên Python và được tối ưu bằng C++ chạy đa luồng trên CPU rất nhanh (~2.8 giây). Tách thành Microservice giao tiếp qua REST API + `X-AI-Service-Token` giúp kiến trúc sạch, đúng chuẩn doanh nghiệp: Laravel chuyên tâm xử lý giao dịch thương mại điện tử an toàn, Python chuyên tâm tính toán dữ liệu lớn mà không làm nghẽn tiến trình Web PHP.

**Câu 3: Khi dự báo ngày thứ 10 trong tương lai, lấy đâu ra doanh số ngày thứ 9 để làm biến `lag_1`?**
- *Trả lời:* Hệ thống áp dụng kỹ thuật **Dự báo đệ quy (Recursive Multi-step Forecasting)**: dùng lịch sử thật đến hôm nay ($T$) để dự báo ngày $T+1$; sau đó lấy chính kết quả dự báo của ngày $T+1$ đưa vào bộ đệm lịch sử làm `lag_1` để dự báo tiếp ngày $T+2$, cứ thế cuốn chiếu đến $T+7$ và $T+30$, tuyệt đối không lấy dữ liệu tương lai chưa xảy ra.

**Câu 4: Những ngày không bán được chiếc Laptop nào (`actual = 0`) thì tính phần trăm sai số MAPE kiểu gì để không bị lỗi chia cho 0?**
- *Trả lời:* Hệ thống sử dụng **Safe Non-Zero MAPE** (chỉ tính trung bình `%` sai số trên các ngày có `actual > 0`, ghi rõ số mẫu bằng `0` bị tách riêng) và tính kèm chỉ số **WAPE** ($\sum |\text{Sai số}| / \sum \text{Thực tế}$) để đánh giá tổng thể công bằng cho cả mặt hàng bán nhanh lẫn mặt hàng bán chậm.

**Câu 5: Vì sao AI không tự động cộng luôn số lượng đề xuất vào kho hoặc tự sinh phiếu nhập?**
- *Trả lời:* Trong nghiệp vụ kho thương mại điện tử, `stock_quantity` phản ánh **hàng vật lý thực sự đang nằm trong kho để bán cho khách**. Đề xuất của AI là số lượng *cần đặt mua thêm từ nhà cung cấp*, hàng chưa hề về tới kho. Chỉ khi nhân viên kho nhận hàng thực tế từ nhà phân phối và Admin xác nhận nhập hàng (kèm chọn nhà cung cấp hợp lệ), hệ thống mới cộng `stock_quantity` trong giao dịch `DB::transaction()`.
