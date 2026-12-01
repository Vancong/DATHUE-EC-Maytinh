# 10. MÔ-ĐUN AI DỰ BÁO NHU CẦU BÁN HÀNG & ĐỀ XUẤT NHẬP KHO (AI DEMAND FORECASTING)

Tài liệu này trình bày chi tiết cơ sở lý thuyết, kiến trúc kỹ thuật, quy trình tiền xử lý dữ liệu, kỹ thuật tạo đặc trưng (Feature Engineering), cơ chế dự báo nhiều bước và thuật toán đề xuất nhập kho của mô-đun **TechStore AI Demand Forecasting & Inventory Recommendation**.

---

## 1. Tổng Quan Bài Toán Nghiệp Vụ

Trong kinh doanh bán lẻ máy tính, linh kiện phần cứng và Gaming Gear tại **TechStore**, bài toán quản trị hàng tồn kho luôn đối mặt với hai rủi ro đối nghịch:
1. **Thiếu hụt hàng hóa (Stockout):** Các mặt hàng phụ kiện bán chạy (chuột gaming, ổ cứng SSD, RAM, tai nghe) dễ bị đứt hàng vào dịp cuối tuần hoặc kỳ khuyến mãi nếu chỉ nhìn vào ngưỡng cố định `min_stock`.
2. **Đọng vốn tồn kho (Overstock):** Các dòng máy trạm, Laptop flagship trị giá 50–110 triệu VNĐ có tốc độ tiêu thụ chậm; nhập dư thừa sẽ gây ứ đọng vốn lưu động và giảm giá trị theo chu kỳ ra mắt chip mới.

Mô-đun AI giải quyết trực tiếp **3 bài toán cốt lõi**:
- **Bài toán 1:** Dự báo số lượng bán kỳ vọng theo từng sản phẩm trong **7 ngày** và **30 ngày** tiếp theo.
- **Bài toán 2:** Phân tích rủi ro thiếu hụt (`CRITICAL`, `WARNING`), cân đối (`NORMAL`) hoặc dư thừa (`OVERSTOCK`).
- **Bài toán 3:** Tính toán số lượng đề xuất nhập kho tối ưu dựa trên nhu cầu dự báo, thời gian chờ cung ứng (Lead Time) và mức tồn kho an toàn (Safety Stock).

---

## 2. XGBoost Là Gì & Tại Sao Chọn XGBoost?

### 2.1. XGBoost là gì?
**XGBoost (eXtreme Gradient Boosting)** là thuật toán học máy thuộc họ **Gradient Boosted Decision Trees (GBDT)**. Thay vì huấn luyện một cây quyết định đơn lẻ, XGBoost xây dựng tuần tự một tập hợp $K$ cây hồi quy (CART):

$$\hat{y}_i = \sum_{k=1}^{K} f_k(x_i), \quad f_k \in \mathcal{F}$$

Ở mỗi vòng lặp $t$, cây mới $f_t$ được huấn luyện để khớp với đạo hàm bậc nhất (gradient) và đạo hàm bậc hai (hessian) của hàm mất mát, kết hợp thành phần điều chuẩn $L_1$ (`reg_alpha`) và $L_2$ (`reg_lambda`) nhằm kiểm soát độ phức tạp và chống quá khớp (overfitting).

### 2.2. Lý do chọn XGBoost cho Đồ án TechStore
1. **Hiệu quả vượt trội trên dữ liệu bảng chuỗi thời gian bán lẻ (Tabular Time-Series):** Các cuộc thi dự báo nhu cầu bán lẻ lớn (như M5 Forecasting) chứng minh GBDT/XGBoost xử lý đồng thời nhiều chuỗi sản phẩm (global cross-learning) hiệu quả hơn mô hình ARIMA đơn biến khi có sự kết hợp của yếu tố lịch, giá bán và khuyến mãi.
2. **Hỗ trợ hàm mục tiêu đếm Poisson (`count:poisson`):** Doanh số bán hàng ngày của từng mã SKU là số không âm ($y \ge 0$) và chứa nhiều ngày bằng `0` (đặc biệt với Laptop cao cấp). Hàm mục tiêu Poisson đảm bảo đầu ra luôn dương và mô hình hóa tự nhiên phân phối đếm.
3. **Tối ưu hoàn toàn trên CPU:** Với thuật toán phân giỏ histogram (`tree_method="hist"`), quá trình huấn luyện hàng nghìn bản ghi chỉ mất **2–5 giây trên CPU tiêu chuẩn**, không yêu cầu GPU và không phát sinh chi phí gọi API đám mây.
4. **Khả năng giải thích minh bạch (Explainability):** Cung cấp trọng số đóng góp của từng đặc trưng (`feature_importances`), phục vụ trực tiếp cho việc giải trình khoa học khi bảo vệ đồ án.

---

## 3. Kiến Trúc Tích Hợp Hệ Thống

```mermaid
flowchart TD
    subgraph Laravel["Hệ Thống Chính – Laravel 13 (PHP 8.3)"]
        AdminUI["Giao diện Admin AI (Blade + Tailwind 4 + Chart.js)"]
        Controller["AIForecastController"]
        FcSvc["ForecastService & InventoryRecommendationService"]
        HttpClient["AIServiceClient (HTTP + X-AI-Service-Token)"]
    end

    subgraph Database["Cơ Sở Dữ Liệu MySQL 8"]
        BizTables[("products, orders, order_items")]
        DemoTable[("ai_demo_daily_sales (Marked Demo Source)")]
        AIRuns[("ai_forecast_runs & ai_forecast_results")]
    end

    subgraph PythonAI["Microservice Độc Lập – Python FastAPI (Port 8001)"]
        Routers["FastAPI Routers + Token Security"]
        DataProc["Data Processor (Continuous Daily Grid)"]
        FeatEng["Feature Engineering (22 Causal Features)"]
        Trainer["XGBoost Trainer & Evaluator (Train/Val/Test)"]
        RecEngine["Inventory Recommender Engine"]
        ModelStore[("Saved Artifacts (.joblib & metadata.json)")]
    end

    AdminUI --> Controller --> FcSvc --> HttpClient
    HttpClient -- "REST JSON + X-AI-Service-Token" --> Routers
    Routers --> DataProc & Trainer & RecEngine
    DataProc -- "Read-Only SELECT" --> BizTables & DemoTable
    DataProc --> FeatEng --> Trainer
    Trainer <--> ModelStore
    FcSvc -- "Lưu lịch sử chạy & kết quả dự báo" --> AIRuns
```

**Nguyên tắc phân tách trách nhiệm (Separation of Concerns):**
- **Laravel** chịu trách nhiệm xác thực quản trị viên (`AdminMiddleware`), lưu lịch sử phiên dự báo (`ai_forecast_runs`, `ai_forecast_results`), hiển thị biểu đồ và quản lý toàn bộ giao dịch tồn kho thực tế.
- **Python FastAPI** chỉ truy cập **Read-Only (`SELECT`)** vào dữ liệu lịch sử để huấn luyện, dự báo và đánh giá; tuyệt đối không tự ý ghi đè `products.stock_quantity` hay tạo phiếu nhập kho.
- Nếu Python AI Service tạm dừng (offline), các luồng mua hàng, giỏ hàng, thanh toán COD và quản trị kho của TechStore vẫn vận hành bình thường 100%.

---

## 4. Thiết Kế Dữ Liệu Đầu Vào & Quy Tắc Nghiệp Vụ

### 4.1. Quy tắc xác định doanh số bán thực tế
Đồng bộ chặt chẽ với phương thức `OrderService::updateStatus()` của TechStore:
- **Chỉ tính đơn hàng có `order_status = 'delivered'` và `deleted_at IS NULL`**.
- Các đơn `pending`, `confirmed`, `processing`, `shipping`, `cancelled`, `failed_delivery` **tuyệt đối bị loại trừ** để không làm sai lệch nhu cầu thực tế.
- Gộp nhóm theo `(product_id, DATE(orders.created_at))` trên bảng `order_items`, đảm bảo mỗi đơn hàng chỉ được tổng hợp đúng 1 lần.

### 4.2. Phân biệt ngày không phát sinh giao dịch và dữ liệu khuyết
- Với mỗi sản phẩm đang hoạt động (`is_active = 1`), hệ thống tạo lưới ngày liên tục `pd.date_range(prod_start_date, global_end_date, freq='D')`.
- Những ngày sản phẩm đang mở bán nhưng không có đơn hàng `delivered` được gán chính xác `quantity_sold = 0.0` (ngày bán bằng 0 thực tế, không phải lỗi mất dữ liệu).
- Giá bán `selling_price` ở những ngày 0 đơn được điền tiến về phía trước (`ffill` từ quá khứ, không bao giờ dùng `bfill` từ tương lai để chống rò rỉ dữ liệu).
- Với sản phẩm mới vừa tạo (`created_at` gần đây), lưới ngày chỉ bắt đầu từ ngày sản phẩm tồn tại thay vì điền số 0 giả tạo về trước khi ra mắt.

### 4.3. Bổ sung dữ liệu đơn hàng lịch sử 180 ngày (`HistoricalOrderSeeder`)
- Hệ thống huấn luyện và dự báo **100% trực tiếp từ bảng `orders` và `order_items`** (`order_status = 'delivered'`), hoàn toàn không lấy từ bất kỳ bảng dữ liệu demo giả lập nào.
- Để đảm bảo đủ độ dài chuỗi thời gian 180 ngày cho các biến trễ dài hạn (`lag_30`, `rolling_mean_30`), seeder `HistoricalOrderSeeder` tạo sẵn lịch sử đơn hàng hoàn tất liên tục (`2.985` đơn `delivered`, `4.111` dòng sản phẩm) khớp chính xác với `products.sold_quantity` của 19 mặt hàng đang kinh doanh.

---

## 5. Feature Engineering & Dự Báo Đệ Quy Nhiều Bước

### 5.1. Danh sách 22 đặc trưng nhân quả (Strictly Causal Features)
Mọi biến trễ và thống kê trượt tại ngày $t$ chỉ được phép tính trên chuỗi quá khứ $\le t - 1$ (`shift(1)` trước khi `rolling`):
1. **Nhóm biến trễ (Autoregressive Lags):** `lag_1`, `lag_7`, `lag_14`, `lag_30`.
2. **Nhóm trung bình & độ lệch chuẩn trượt:** `rolling_mean_7`, `rolling_mean_14`, `rolling_mean_30`, `rolling_std_7`.
3. **Nhóm động lượng & tính ngắt quãng:**
   - `momentum_7_30 = rolling_mean_7 / (rolling_mean_30 + 0.1)` (đo tốc độ tăng/giảm ngắn hạn so với trung hạn).
   - `zero_rate_14`: tỷ lệ ngày không bán được hàng trong 14 ngày gần nhất.
4. **Nhóm thời gian & chu kỳ lịch:** `day_of_week`, biến đổi lượng giác tuần hoàn `dow_sin`, `dow_cos`, `day_of_month`, `month`, `is_weekend`, `is_payday_window` (các ngày 1–3, 10–12, 25–27).
5. **Nhóm giá, khuyến mãi & quy mô cơ sở:** `selling_price`, `log_selling_price`, `discount_rate`, `is_promotion`, và `product_train_mean` (mức cầu trung bình của sản phẩm **chỉ tính trên tập Train**).

### 5.2. Dự báo nhiều bước (Recursive Multi-Step Forecasting – 7 & 30 ngày)
Tại thời điểm dự báo $T$, để dự báo cho $h = 1, 2, \dots, H$ ($H \in \{7, 30\}$):
- Bước $T + 1$: tính vector đặc trưng từ lịch sử thực tế đã biết đến ngày $T$, dự báo $\hat{y}_{T+1} = \max(0, f_{\text{XGB}}(x_{T+1}))$.
- Đưa $\hat{y}_{T+1}$ vào bộ đệm lịch sử để tính `lag_1`, `rolling_mean_7`,... cho bước $T + 2$, kết hợp các biến lịch xác định trước của ngày $T + 2$ và mức giá hiện hành đã biết.
- **Xử lý sản phẩm mới (Cold-Start):** Nếu sản phẩm có `< 7` ngày lịch sử, hệ thống tự động chuyển sang ước lượng bảo thủ theo trung bình danh mục/phân khúc giá và gắn cờ `cold_start_fallback`.

---

## 6. Công Thức Đề Xuất Nhập Kho & Phân Loại Rủi Ro

Gọi:
- $H \in \{7, 30\}$: Chu kỳ bao phủ nhu cầu do Admin chọn.
- $\hat{D}_H$: Tổng nhu cầu dự báo trong $H$ ngày; $\bar{d} = \hat{D}_H / H$: Nhu cầu trung bình mỗi ngày.
- $L$: Thời gian chờ cung ứng hàng (`lead_time_days`, mặc định `5` ngày — giả định cấu hình có thể chỉnh sửa).
- $S_{\text{days}}$: Số ngày dự phòng tối thiểu (`safety_stock_days`, mặc định `2` ngày), hệ số mức phục vụ $Z = 1.65$ (95%).

Các đại lượng được tính toán minh bạch, **không cộng trùng Safety Stock**:

$$\text{Safety Stock} = \left\lceil \max\left(Z \cdot \sigma_d \cdot \sqrt{L},\; \bar{d} \cdot S_{\text{days}}\right) \right\rceil \quad (\text{bằng } 0 \text{ nếu } \hat{D}_H \approx 0)$$

$$\text{Reorder Point (ROP)} = \left\lceil \bar{d} \cdot L + \text{Safety Stock} \right\rceil$$

$$\text{Target Stock} = \left\lceil \max(\hat{D}_H,\; \bar{d} \cdot L) + \text{Safety Stock} \right\rceil$$

$$\text{Recommended Quantity} = \max\left(0,\; \text{Target Stock} - \text{Available Stock} - \text{Incoming Stock}\right)$$

### Phân loại 4 mức độ cảnh báo:
| Mức Cảnh Báo | Điều Kiện Kích Hoạt | Hành Động Khuyến Nghị |
|:---|:---|:---|
| **CRITICAL** | `Available Stock <= 0` hoặc `Available Stock < d_bar * Lead Time` | Nguy cơ đứt hàng trước khi nhà cung cấp kịp giao; ưu tiên nhập kho ngay. |
| **WARNING** | Không thuộc CRITICAL nhưng `Available Stock <= ROP` hoặc `<= min_stock` hoặc `Recommended Quantity > 0` | Tồn kho thấp hơn ngưỡng an toàn kỳ tới; lên kế hoạch nhập bổ sung. |
| **NORMAL** | Tồn kho đáp ứng đủ nhu cầu dự báo + Safety Stock và không vượt ngưỡng dư thừa | Duy trì theo dõi định kỳ, chưa cần nhập thêm. |
| **OVERSTOCK** | `Available Stock > max(3 * min_stock, 15)` và số ngày đủ bán `Days of Supply > 75` ngày | Tồn kho quay vòng quá chậm; tạm dừng nhập mới và cân nhắc khuyến mãi xả kho. |
