<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>إنشاء حساب جديد</title>
  <style>
    * { box-sizing: border-box; font-family: system-ui, -apple-system, sans-serif; }
    body {
      margin: 0;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      background: #0f172a;
      color: #e2e8f0;
      padding: 16px;
    }
    .card {
      width: 100%;
      max-width: 400px;
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 16px;
      padding: 24px;
      box-shadow: 0 20px 40px rgba(0, 0, 0, 0.35);
    }
    h1 { margin: 0 0 8px; font-size: 22px; text-align: center; color: #38bdf8; }
    p.sub { margin: 0 0 20px; font-size: 13px; text-align: center; color: #94a3b8; }
    label { display: block; font-size: 13px; margin-bottom: 6px; color: #cbd5e1; }
    input {
      width: 100%;
      padding: 12px;
      border-radius: 10px;
      border: 1px solid #475569;
      background: #0f172a;
      color: #f8fafc;
      font-size: 15px;
      margin-bottom: 14px;
      outline: none;
    }
    input:focus { border-color: #38bdf8; }
    button {
      width: 100%;
      padding: 12px;
      border: none;
      border-radius: 10px;
      background: #0284c7;
      color: #fff;
      font-size: 15px;
      font-weight: 600;
      cursor: pointer;
    }
    button:disabled { opacity: 0.6; cursor: not-allowed; }
    .result {
      margin-top: 16px;
      padding: 12px;
      border-radius: 10px;
      font-size: 13px;
      line-height: 1.6;
      display: none;
      word-break: break-word;
      white-space: pre-wrap;
    }
    .result.ok { display: block; background: #064e3b; border: 1px solid #10b981; color: #d1fae5; }
    .result.err { display: block; background: #450a0a; border: 1px solid #ef4444; color: #fee2e2; }
  </style>
</head>
<body>
  <div class="card">
    <h1>إنشاء حساب جديد</h1>
    <p class="sub">أدخل اسم المستخدم وكلمة المرور للحصول على رقم حساب</p>

    <form id="registerForm">
      <label for="username">اسم المستخدم</label>
      <input id="username" type="text" required minlength="3" maxlength="50" autocomplete="username" />

      <label for="password">كلمة المرور</label>
      <input id="password" type="password" required minlength="4" autocomplete="new-password" />

      <button id="submitBtn" type="submit">إنشاء الحساب</button>
    </form>

    <div id="resultBox" class="result"></div>
  </div>

  <script>
    const API_URL = "https://login-api-yj15.onrender.com/register.php";

    const form = document.getElementById("registerForm");
    const submitBtn = document.getElementById("submitBtn");
    const resultBox = document.getElementById("resultBox");

    function showMessage(text, isOk) {
      resultBox.className = "result " + (isOk ? "ok" : "err");
      resultBox.textContent = text;
    }

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const username = document.getElementById("username").value.trim();
      const password = document.getElementById("password").value;

      submitBtn.disabled = true;
      submitBtn.textContent = "جاري الإنشاء...";
      resultBox.className = "result";
      resultBox.textContent = "";

      try {
        const response = await fetch(API_URL, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ username, password }),
        });

        const rawText = await response.text();
        let data = null;

        try {
          data = JSON.parse(rawText);
        } catch {
          showMessage(
            `الرد ليس JSON (HTTP ${response.status}):\n${rawText.slice(0, 250)}`,
            false
          );
          return;
        }

        if (!response.ok || !data.success) {
          showMessage(
            `خطأ (HTTP ${response.status}): ${data.error || data.message || JSON.stringify(data)}`,
            false
          );
          return;
        }

        showMessage(
          `تم إنشاء الحساب بنجاح!\nاسم المستخدم: ${data.username}\nرقم الحساب: ${data.account_number}`,
          true
        );
        form.reset();
      } catch (err) {
        showMessage(`فشل الاتصال بالشبكة: ${err.message}`, false);
      } finally {
        submitBtn.disabled = false;
        submitBtn.textContent = "إنشاء الحساب";
      }
    });
  </script>
</body>
</html>
