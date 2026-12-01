# 11. ĐÁNH GIÁ ĐỘ CHÍNH XÁC MÔ HÌNH AI (AI MODEL EVALUATION)

Tài liệu này mô tả phương pháp phân chia dữ liệu chuỗi thời gian, định nghĩa toán học của bộ chỉ số đánh giá, cơ chế xử lý an toàn trường hợp `actual = 0` đối với MAPE và kết quả thực nghiệm thực tế của mô hình XGBoost so với các mô hình cơ sở (Baselines).

---

## 1. Chiến Lược Chia Tập Dữ Liệu Theo Thời Gian (Chronological Split)

Khác với bài toán phân loại/hồi quy thông thường, dữ liệu chuỗi thời gian **tuyệt đối không được chia ngẫu nhiên (`random_split` / `shuffle=True`)** vì sẽ làm các quan sát tương lai rò rỉ vào tập huấn luyện (Lookahead Data Leakage).

Hệ thống áp dụng chiến lược chia chặt chẽ theo trục thời gian trên tập ngày duy nhất đã sắp xếp tăng dần:

```mermaid
flowchart LR
    T1["Training Set (70% đầu)\n2026-06-04 → 2026-10-06\n(2.375 mẫu)"] --> T2["Validation Set (15% kế tiếp)\n2026-10-07 → 2026-11-02\n(513 mẫu – Early Stopping)"] --> T3["Held-out Test Set (15% cuối)\n2026-11-03 → 2026-11-30\n(513 mẫu – Đánh giá độc lập)"]
```

- **Chống rò rỉ thống kê (Zero Statistical Leakage):** Ngưỡng cắt ngoại lai (`outlier_caps` bậc phân vị 99%) và giá trị trung bình cơ sở từng sản phẩm (`product_train_mean`) chỉ được ước lượng trên **Training Set**, sau đó ánh xạ sang Validation Set và Test Set.
- **Kiểm định chéo chuỗi thời gian:** Kết hợp thêm `TimeSeriesSplit` (expanding window) trên khối Train + Validation để kiểm tra tính ổn định của sai số qua các giai đoạn mùa vụ khác nhau.
- **Lựa chọn hàm mục tiêu khách quan:** Trong bước huấn luyện, hệ thống thử nghiệm cả `count:poisson` và `reg:squarederror`, chọn mô hình có **Validation MAE** thấp hơn (với dừng sớm `early_stopping_rounds = 25`), và chỉ đánh giá đúng **1 lần duy nhất** trên **Held-out Test Set**.

---

## 2. Hệ Thống Chỉ Số Đánh Giá Khoa Học

Với $N$ quan sát trên tập Test, gọi $y_i$ là số lượng bán thực tế và $\hat{y}_i = \max(0, \hat{y}_i)$ là số lượng dự báo:

### 2.1. MAE (Mean Absolute Error – Sai số tuyệt đối trung bình)
$$\text{MAE} = \frac{1}{N} \sum_{i=1}^{N} |y_i - \hat{y}_i|$$
- **Ý nghĩa:** Trung bình mỗi ngày dự báo lệch bao nhiêu chiếc sản phẩm so với thực tế. Cùng đơn vị đo (chiếc) nên trực quan nhất cho quản trị kho.

### 2.2. RMSE (Root Mean Squared Error – Căn bậc hai sai số toàn phương trung bình)
$$\text{RMSE} = \sqrt{\frac{1}{N} \sum_{i=1}^{N} (y_i - \hat{y}_i)^2}$$
- **Ý nghĩa:** Phạt nặng các sai số lớn đột biến (ví dụ các ngày cao điểm cuối tuần hoặc khuyến mãi).

### 2.3. Safe Non-Zero MAPE & Giới hạn của chỉ số MAPE
Công thức MAPE cổ điển chia trực tiếp cho $y_i$, dẫn tới lỗi chia cho `0` (`Infinity` / `NaN`) ở những ngày sản phẩm không phát sinh đơn hàng ($y_i = 0$). Hệ thống triển khai **Safe Non-Zero MAPE**:

$$\text{MAPE}_{\text{safe}} = \frac{100\%}{|S_+|} \sum_{i \in S_+} \frac{|y_i - \hat{y}_i|}{y_i}, \quad S_+ = \{i \in \{1 \dots N\} : y_i > 0\}$$

- Nếu $|S_+| = 0$ (toàn bộ chuỗi thực tế bằng 0), hệ thống trả về `null` thay vì chia cho 0, đồng thời ghi nhận rõ số mẫu `nonzero_actual_count` và `zero_actual_count`.
- **Giới hạn học thuật của MAPE trong bán lẻ linh kiện / máy tính:** Khi mặt hàng bán chậm có $y_i = 1$ chiếc và mô hình dự báo $\hat{y}_i = 0.5$ hoặc $1.5$ chiếc, sai số tuyệt đối chỉ là `0.5` chiếc nhưng sai số phần trăm lên tới `50%`. Do đó, hệ thống cung cấp song song chỉ số **WAPE (Weighted Absolute Percentage Error)**:

$$\text{WAPE} = \frac{\sum_{i=1}^{N} |y_i - \hat{y}_i|}{\sum_{i=1}^{N} y_i} \times 100\%$$

---

## 3. Các Mô Hình Cơ Sở (Baselines) Đối Chiếu

Để chứng minh giá trị thực tế của mô hình học máy, XGBoost được đặt lên bàn cân trực tiếp trên cùng tập Test (`513` mẫu) với 2 phương pháp dự báo thống kê kinh điển:
1. **Baseline 1 – Trung Bình Trượt 7 Ngày (`Moving Average 7D / MA-7`):** Dự báo ngày $t$ bằng trung bình số lượng bán của 7 ngày liền trước ($\frac{1}{7}\sum_{k=1}^7 y_{t-k}$).
2. **Baseline 2 – Cùng Ngày Tuần Trước (`Seasonal Naive Lag-7`):** Dự báo ngày $t$ bằng đúng số lượng bán của cùng thứ tuần trước ($y_{t-7}$).

---

## 4. Kết Quả Thực Nghiệm Thực Tế Trên Dữ Liệu TechStore

Kết quả huấn luyện thực tế phiên bản `xgb-v20261201` (`xgboost_poisson`) trên 19 sản phẩm đang kinh doanh (`3.401` mẫu sau khi tạo biến trễ: `2.375` Train, `513` Validation, `513` Test — trong đó Test có `390` mẫu `actual > 0` và `123` mẫu `actual = 0`):

| Mô Hình Dự Báo | MAE (chiếc) ↓ | RMSE (chiếc) ↓ | Safe MAPE (`actual > 0`) ↓ | WAPE ↓ | Nhận Xét Thực Nghiệm |
|:---|---:|---:|---:|---:|:---|
| **XGBoost Regressor (`xgboost_poisson`)** | **1.1825** | **1.6971** | **47.45%** | **48.38%** | **Đạt độ chính xác tốt nhất trên cả 4 thước đo (dữ liệu `orders` thực tế)** |
| Baseline Trung Bình 7 Ngày (`MA-7`) | 1.2651 | 1.7680 | 54.95% | 51.75% | Phản ứng trễ với nhịp tăng vọt vào Thứ Bảy/Chủ Nhật & ngày khuyến mãi |
| Baseline Cùng Thứ Tuần Trước (`Lag-7`) | 1.5056 | 2.1093 | 72.87% | 61.59% | Nhạy cảm cao với nhiễu ngẫu nhiên Poisson của từng ngày đơn lẻ |

### Phân tích kết quả khoa học:
- **Mức cải thiện:** XGBoost giảm **6.53% MAE** (và giảm **7.50 điểm phần trăm Safe MAPE**) so với `MA-7`, đồng thời giảm **21.46% MAE** so với `Lag-7`.
- **Nguyên nhân hợp lý:** Dữ liệu nhu cầu bán lẻ chịu nhiễu đếm ngẫu nhiên tự nhiên (Poisson variance), nên không thể có tỷ lệ chính xác ảo 95–99% nếu không gian lận dữ liệu. Nhờ kết hợp đồng thời xu hướng dài hạn (`product_train_mean`, `rolling_mean_30`), chu kỳ thứ trong tuần (`day_of_week`, `dow_sin`) và biến khuyến mãi, XGBoost nắm bắt được đỉnh bán cuối tuần mà `MA-7` bỏ lỡ, đồng thời làm mượt nhiễu tốt hơn `Lag-7`.
- **Cơ chế trung thực:** Nếu người quản trị huấn luyện trên một tập dữ liệu mới mà XGBoost không vượt qua được `MA-7`, cờ `beats_baseline_ma7` sẽ trả về `false` và hiển thị trung thực trên trang `Đánh Giá Mô Hình AI` để kỹ sư điều chỉnh đặc trưng.
