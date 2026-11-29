/* Có thể ghi đè API_BASE nếu frontend và backend chạy khác thư mục/domain.
   Mặc định API được đặt cùng thư mục public: /api/v1 */
window.LMS_CONFIG = window.LMS_CONFIG || {
  API_BASE: './api/v1'
};
