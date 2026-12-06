# অন্য কম্পিউটারে অ্যাপটা চালানো (Windows)

এই গাইড একটা নতুন Windows কম্পিউটারে অ্যাপ বসিয়ে **পরীক্ষার জন্য** চালানোর নিয়ম। এখানে সব ডেটা বানানো (ডেমো)। আসল ক্লিনিকে চালু করার নিয়ম আলাদা। তার জন্য হোস্টিং, ব্যাকআপ আর নিরাপত্তার কাজ আগে শেষ করতে হবে (M15)।

সময় লাগবে প্রায় ৩০–৪৫ মিনিট, বেশিরভাগ সময় যাবে ডাউনলোডে।

---

## SQL ফাইল লাগবে না

এই অ্যাপের কোনো `.sql` ফাইল নেই, আর দরকারও নেই।

ডেটাবেসের সব টেবিল বানানোর নিয়ম প্রজেক্টের ভেতরেই লেখা আছে:
- **টেবিলের নকশা** আছে `database/migrations/` ফোল্ডারে (প্রায় ৬০টা ফাইল)।
- **ডেমো ডেটা** আছে `database/seeders/` ফোল্ডারে: ডেমো রোগী, অ্যাপয়েন্টমেন্ট, বিল, অ্যাকাউন্ট।

নিচের ধাপ ৫-এর একটা কমান্ড এই দুটো থেকে পুরো ডেটাবেস নিজেই বানিয়ে দেয়। প্রতিবার এভাবে বানালে সবসময় সর্বশেষ নকশার ডেটাবেস পাওয়া যায়।

> নিজের কম্পিউটারের **হুবহু একই ডেটা** অন্য কম্পিউটারে নিতে চাইলে তখন SQL ফাইল লাগে। সেটা কীভাবে বানাবেন, তা নিচে "নিজের ডেটা সাথে নেওয়া" অংশে আছে।

---

## ১. যা ইনস্টল করতে হবে

| সফটওয়্যার | কেন লাগে | কোথা থেকে |
|---|---|---|
| **XAMPP** (PHP 8.2 বা নতুন) | PHP আর MySQL ডেটাবেস | apachefriends.org |
| **Composer** | PHP-র লাইব্রেরি নামানোর জন্য | getcomposer.org (Windows Installer) |
| **Node.js** (20 বা নতুন, LTS) | ডিজাইন (CSS/JS) বানানোর জন্য | nodejs.org |
| **Git** | GitHub থেকে কোড নামানোর জন্য | git-scm.com |

কয়েকটা খেয়াল রাখার বিষয়:
- XAMPP ইনস্টল করুন `C:\xampp`-এ।
- Composer ইনস্টলের সময় PHP-র ঠিকানা চাইলে দিন `C:\xampp\php\php.exe`।
- বাকিগুলো সাধারণ Next → Next দিয়ে ইনস্টল করলেই হবে।

### PHP-র কিছু অংশ চালু করা

1. Notepad দিয়ে `C:\xampp\php\php.ini` খুলুন।
2. নিচের লাইনগুলো খুঁজুন। কোনোটার শুরুতে `;` থাকলে মুছে দিন:
   ```
   extension=intl
   extension=gd
   extension=zip
   extension=sodium
   extension=pdo_mysql
   extension=mbstring
   extension=fileinfo
   ```
3. সেভ করুন।

### সব ঠিক আছে কি না দেখা

একটা নতুন **Command Prompt** খুলে চারটা কমান্ড দিন। প্রতিটা একটা version নম্বর দেখালে ঠিক আছে:
```
php -v
composer -V
node -v
git --version
```
`php` চিনতে না পারলে `C:\xampp\php` ফোল্ডারটা Windows-এর PATH-এ যোগ করুন। তারপর Command Prompt বন্ধ করে আবার খুলুন।

---

## ২. MySQL চালু করা

1. **XAMPP Control Panel** খুলুন।
2. **MySQL**-এর পাশে **Start** চাপুন। সবুজ হলে চালু হয়েছে। Apache চালু করার দরকার নেই।
3. **MySQL**-এর পাশের **Admin** চাপুন। phpMyAdmin খুলবে।
4. **Databases** ট্যাবে নাম দিন `dental_clinic`, collation বেছে নিন `utf8mb4_unicode_ci`, তারপর **Create** চাপুন।

> কম্পিউটার রিস্টার্টের পর MySQL নিজে থেকে চালু হয় না। প্রতিবার XAMPP থেকে Start দিতে হবে।

---

## ৩. কোড নামানো

1. Command Prompt-এ কোড রাখার ফোল্ডারে যান, যেমন:
   ```
   cd D:\
   git clone https://github.com/shahjadatawhid/dental-clinic-test.git
   cd dental-clinic-test
   ```
2. রিপো private হলে GitHub লগইন চাইবে। আপনার অ্যাকাউন্ট দিয়ে ঢুকুন।
3. Git ছাড়াও কোড নেওয়া যায়: GitHub পাতায় **Code → Download ZIP** চেপে নামিয়ে খুলে নিন।

---

## ৪. লাইব্রেরি নামানো আর সেটিং

প্রজেক্ট ফোল্ডারের ভেতরে এই কমান্ডগুলো একটা একটা করে চালান:
```
composer install
npm install
copy .env.example .env
php artisan key:generate
npm run build
```

- **`composer install`** আর **`npm install`** কয়েক মিনিট নিতে পারে।
- **`.env`** ফাইলে অ্যাপের সেটিং থাকে। XAMPP-এ সাধারণত কিছু বদলাতে হয় না। MySQL-এ পাসওয়ার্ড দেওয়া থাকলে `DB_PASSWORD=`-এর পরে সেটা লিখুন।

---

## ৫. ডেটাবেস বানানো (SQL ফাইলের কাজটা এটাই করে)

```
php artisan migrate --seed
php artisan storage:link
```

`migrate --seed` সব টেবিল বানায়, তারপর ডেমো ডেটা ভরে দেয়। প্রায় ২,০০০ ডেমো রোগী আর তাদের অ্যাপয়েন্টমেন্ট, বিল আর হিসাব তৈরি হয়, তাই কয়েক মিনিট লাগে।

কম ডেমো রোগী চাইলে কমান্ড চালানোর আগে `.env`-এ লিখুন, যেমন `DEMO_PATIENTS=300`।

---

## ৬. অ্যাপ চালানো

প্রজেক্ট ফোল্ডারে দুটো আলাদা Command Prompt খুলে দুটোতে একটা করে কমান্ড চালান:

| উইন্ডো | কমান্ড | কাজ |
|---|---|---|
| ১ | `php artisan serve` | অ্যাপ চালায় |
| ২ | `php artisan queue:work` | ইমপোর্টের মতো পেছনের কাজ চালায় |

তারপর ব্রাউজারে খুলুন: **http://127.0.0.1:8000**

উইন্ডো দুটো খোলা থাকা পর্যন্তই অ্যাপ চলে। বন্ধ করলে অ্যাপও বন্ধ হয়ে যায়।

### লগইন

পাসওয়ার্ড সবার জন্য `password`।

| ভূমিকা | ইমেইল |
|---|---|
| System admin | `system-admin@clinic.test` |
| Owner | `owner@clinic.test` |
| Manager | `manager@clinic.test` |
| Receptionist | `receptionist@clinic.test` |
| Doctor | `doctor@clinic.test` |
| Accountant | `accountant@clinic.test` |
| Lab coordinator | `lab-coordinator@clinic.test` |
| Inventory staff | `inventory-staff@clinic.test` |

---

## ৭. পরের বার চালানো

একবার সব বসানো হয়ে গেলে প্রতিদিন শুধু তিনটা কাজ:
1. XAMPP-এ MySQL **Start** দিন।
2. প্রজেক্ট ফোল্ডারে `php artisan serve` আর `php artisan queue:work` চালান।
3. ব্রাউজারে http://127.0.0.1:8000 খুলুন।

### কোডের নতুন আপডেট আনা

```
git pull
composer install
npm install
npm run build
php artisan migrate
```

---

## নিজের ডেটা সাথে নেওয়া (ঐচ্ছিক)

এই অংশ তখনই লাগবে, যখন ডেমো ডেটা নতুন করে না বানিয়ে এক কম্পিউটারের হুবহু ডেটা অন্যটায় নিতে চান।

**পুরনো কম্পিউটারে:**
1. phpMyAdmin খুলে বাঁ পাশে `dental_clinic` ডেটাবেসে ক্লিক করুন।
2. **Export** → **Go** চাপুন।
3. একটা `dental_clinic.sql` ফাইল নামবে।

**নতুন কম্পিউটারে:**
1. ধাপ ৫-এর `migrate --seed` চালাবেন না।
2. phpMyAdmin-এ খালি `dental_clinic` ডেটাবেস বানান।
3. **Import** খুলে ফাইলটা বেছে **Go** চাপুন।
4. তারপর `php artisan storage:link` চালান।

> এই SQL ফাইলে রোগী আর টাকার সব ডেটা থাকে। আসল রোগীর ডেটা হলে ফাইলটা কখনো GitHub-এ, ইমেইলে বা খোলা জায়গায় রাখবেন না।

---

## সমস্যা হলে

| যা দেখছেন | যা করবেন |
|---|---|
| `could not find driver` বা `extension ... missing` | `php.ini`-তে ধাপ ১-এর লাইনগুলোর `;` মুছুন, তারপর Command Prompt আবার খুলুন |
| `SQLSTATE[HY000] [2002]` বা `Connection refused` | XAMPP-এ MySQL চালু নেই। Start দিন |
| `Unknown database 'dental_clinic'` | phpMyAdmin-এ ডেটাবেস বানান (ধাপ ২) |
| পাতা খোলে কিন্তু ডিজাইন নেই | `npm run build` চালান |
| `No application encryption key` | `php artisan key:generate` চালান |
| ইমপোর্ট "Waiting"-এ আটকে আছে | দ্বিতীয় উইন্ডোতে `php artisan queue:work` চালু করুন |
| ডেটা গুলিয়ে গেছে, নতুন করে শুরু করতে চান | `php artisan migrate:fresh --seed` চালান। **সব ডেটা মুছে** ডেমো আবার বানায় |
