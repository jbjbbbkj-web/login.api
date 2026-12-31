<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إنشاء حساب جديد</title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        body {
            background: linear-gradient(135deg, #0f172a, #1e293b);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            color: #f8fafc;
        }
        .card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 16px;
            width: 100%;
            max-width: 400px;
            padding: 28px 24px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.4);
        }
        h2 {
            text-align: center;
            margin-bottom: 8px;
            font-size: 22px;
            color: #38bdf8;
        }
        .subtitle {
            text-align: center;
            font-size: 13px;
            color: #94a3b8;
            margin-bottom: 24px;
        }
        .form-group {
            margin-bottom: 16px;
        }
        label {
            display: block;
            margin-bottom: 6px;
            font-size: 14px;
            color: #cbd5e1;
        }
        input {
            width: 100%;
            padding: 12px 14px;
            border-radius: 10px;
            border: 1px solid #475569;
            background: #0f172a;
            color: #f8fafc;
            font-size: 15px;
            outline: none;
            transition: border-color 0.2s;
        }
        input:focus {
            border-color: #38bdf8;
        }
        button {
            width: 100%;
            padding: 13px;
            border: none;
            border-radius: 10px;
            background: #0284c7;
            color: #fff;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            transition: background 0.2s;
            margin-top: 8px;
        }
        button:hover {
            background: #0369a1;
        }
        button:disabled {
            background: #475569;
            cursor: not-allowed;
        }
        .result {
            margin-top: 20px;
            padding: 16px;
            border-radius: 12px;
            display: none;
            font-size: 14px;
            line-height: 1.8;
        }
        .result.success {
            display: block;
            background: rgba(16, 185, 129, 0.15);
            border: 1px solid #10b981;
            color: #d1fae5;
        }
        .result.error {
            display: block;
            background: rgba(239, 68, 68, 0.15);
            border: 1px solid #ef4444;
            color: #fee2e2;
        }
        .info-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: rgba(15, 23, 42, 0.6);
            padding: 8px 12px;
            border-radius: 8px;
            margin-top: 8px;
            font-family: monospace;
            font-size: 15px;
        }
        .copy-btn {
            width: auto;
            padding: 4px 10px;
            margin: 0;
            font-size: 12px;
            background: #10b981;
            border-radius: 6px;
        }
    </style>
</head>
<body>

<div class="card">
    <h2>إنشاء حساب جديد</h2>
    <p class="subtitle">أدخل اسم المستخدم وكلمة المرور للحصول على رقم حساب</p>

    <form id="registerForm">
        <div class="form-group">
            <label for="username">اسم المستخدم</label>
            <input type="text" id="username" placeholder="مثال: أحمد محمد" required>
        </div>

        <div class="form-group">
            <label for="password">كلمة المرور</label>
            <input type="password" id="password" placeholder="أدخل كلمة المرور" required>
        </div>

        <button type="submit" id="submitBtn">إنشاء الحساب</button>
    </form>

    <div id="resultBox" class="result"></div>
</div>

<script>
    // تأكد من مطابقة الرابط لمسار ملف register.php على Render
    const API_URL = "https://login-api-yj15.onrender.com/register.php";

    const form = document.getElementById("registerForm");
    const submitBtn = document.getElementById("submitBtn");
    const resultBox = document.getElementById("resultBox");

    function copyText(text, btn) {
        navigator.clipboard.writeText(text).then(() => {
            const oldText = btn.textContent;
            btn.textContent = "تم النسخ";
            setTimeout(() => btn.textContent = oldText, 1500);
        });
    }

    form.addEventListener("submit", async (e) => {
        e.preventDefault();

        const username = document.getElementById("username").value.trim();
        const password = document.getElementById("password").value;

        if (!username || !password) return;

        submitBtn.disabled = true;
        submitBtn.textContent = "جاري الإنشاء...";
        resultBox.className = "result";
        resultBox.innerHTML = "";

        try {
            const response = await fetch(API_URL, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    username: username,
                    password: password
                })
            });

            const data = await response.json();

            if (data.success) {
                resultBox.className = "result success";
                resultBox.innerHTML = `
                    <strong>${data.message}</strong>
                    <div class="info-row">
                        <span>رقم الحساب: ${data.account_number}</span>
                        <button type="button" class="copy-btn" onclick="copyText('${data.account_number}', this)">نسخ</button>
                    </div>
                    <div class="info-row">
                        <span>كلمة المرور: ${data.password}</span>
                        <button type="button" class="copy-btn" onclick="copyText('${data.password}', this)">نسخ</button>
                    </div>
                `;
                form.reset();
            } else {
                resultBox.className = "result error";
                resultBox.textContent = data.message || "حدث خطأ أثناء إنشاء الحساب";
            }
        } catch (err) {
            resultBox.className = "result error";
            resultBox.textContent = "تعذر الاتصال بالخادم، تأكد من رابط الـ API والإنترنت.";
        } finally {
            submitBtn.disabled = false;
            submitBtn.textContent = "إنشاء الحساب";
        }
    });
</script>

</body>
</html>
