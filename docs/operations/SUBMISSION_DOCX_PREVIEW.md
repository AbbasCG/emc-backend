# معاينة ملفات Word (.docx) في نافذة مراجعة التسليمات: متطلبات الخادم والتحقق قبل النشر

هذا المستند لفريق التشغيل. يشرح كيف يعمل تحويل ملف Word إلى PDF داخل خادم EMC نفسه، وما الذي يجب تجهيزه على الخادم قبل تفعيل الميزة، وكيف تتحقق منها قبل النشر وبعده.

## 1. كيف تعمل

1. المدرب يفتح تسليمًا فيه ملف `.docx`. الواجهة تطلب `GET /api/submissions/{id}/files/{file}/preview` بنفس التوكن ونفس قاعدة الصلاحيات المستعملة في التنزيل (`SubmissionAccess`): الطالب صاحب التسليم، مدرب الدورة نفسها، المشرف.
2. أول طلب لمحتوى جديد ينشئ صفًا في `submission_document_previews` ويضع مهمة `ConvertSubmissionDocumentJob` في الطابور ويردّ `202` («جارٍ تجهيز المعاينة…»). الواجهة تسأل كل 2-5 ثوانٍ (حتى دقيقتين).
3. عامل الطابور (worker) ينسخ الملف إلى مجلد مؤقت خاص، يتحقق منه، يشغّل LibreOffice بدون واجهة، ويحفظ الـPDF الناتج في **التخزين الخاص** (`storage/app/private/submission-previews/..`). لا روابط عامة ولا خدمات خارجية.
4. بعد الجاهزية يردّ الطلب نفسه `200` بالـPDF (`inline`, `no-store`, `nosniff`).

المعاينة مرتبطة بـ**محتوى الملف** (sha256) لا بصف المرفق: ملف مستبدل (محتوى جديد) لا يمكن أن يعرض الـPDF القديم، ومحتوى مطابق عند طالبين يُحوَّل مرة واحدة. الحذف أو الاستبدال يُخرج الملف من الصلاحيات فورًا، والـPDF المتروك يُحذف تلقائيًا (انظر 6).

الملفات المدعومة: `.docx` فقط. `.doc` وExcel وPowerPoint والمضغوطات تبقى «تنزيل فقط».

## 2. ما يتغير في النشر

| البند | التفصيل |
|---|---|
| Migration | `2026_12_07_000001_create_submission_document_previews_table` (جدول جديد، لا يمس جداول موجودة). تُشغَّل بـ `php artisan migrate --force`. |
| حزمة الخادم | LibreOffice (`libreoffice-writer-nogui` أو ما يعادله) + خطوط عربية (انظر 3). |
| عامل الطابور | يجب أن يكون `queue:work` يعمل، ويستمع للطابور المضبوط (`SUBMISSION_PREVIEW_QUEUE`, الافتراضي `default`). بدون عامل يبقى التحويل «قيد التجهيز» ثم تظهر رسالة التأخر. |
| ترتيب النشر | الخلفية أولًا (بدون `SUBMISSION_PREVIEW_SOFFICE` تبقى الميزة مطفأة والواجهة القديمة والجديدة تعرضان «تنزيل فقط»)، ثم الواجهة. |

## 3. تجهيز الخادم (Ubuntu / Debian مثالًا)

```bash
sudo apt-get install -y libreoffice-writer-nogui libreoffice-l10n-ar \
  fonts-noto-core fonts-noto-naskh-arabic fonts-amiri fonts-kacst fonts-liberation2 fonts-crosextra-carlito fonts-crosextra-caladea \
  bubblewrap util-linux     # bwrap للعزل، prlimit للحدود
fc-cache -f
```

- **الخطوط**: بدون خطوط عربية تظهر مربعات بدل الحروف. `fonts-crosextra-*` بدائل متطابقة القياس لـCalibri وCambria، و`fonts-liberation2` لـArial/Times.
- حجم LibreOffice التقريبي على القرص: 400-700MB. أول تشغيل بملف تعريف جديد يستغرق عدة ثوانٍ إضافية (على جهاز مطوّر ويندوز بطيء قاس 25-45 ثانية؛ على لينكس عادةً 3-10 ثوانٍ).

## 4. الإعداد (متغيرات البيئة)

| المتغير | الافتراضي | المعنى |
|---|---|---|
| `SUBMISSION_PREVIEW_SOFFICE` | فارغ | مسار `soffice` (أو اسمه إن كان في PATH). **فارغ = الميزة مطفأة.** |
| `SUBMISSION_PREVIEW_WRAPPER` | فارغ | بادئة أمر للعزل على مستوى النظام، مفصولة بمسافات، و`{workdir}` يُستبدل بمجلد المهمة. |
| `SUBMISSION_PREVIEW_ISOLATION_CONFIRMED` | `false` | تأكيد أن وحدة خدمة العامل نفسها توفّر العزل (انظر 5). |
| `SUBMISSION_PREVIEW_QUEUE` | `default` | اسم الطابور. يُنصح بطابور مخصص `previews` بعامل مستقل (انظر 5). |
| `SUBMISSION_PREVIEW_TIMEOUT` | `90` | أقصى زمن للتحويل بالثواني (لا يقل عن 10). |
| `SUBMISSION_PREVIEW_MAX_SOURCE_MB` | `15` | أكبر ملف مصدر. |
| `SUBMISSION_PREVIEW_MAX_UNPACKED_MB` / `_MAX_PART_MB` | `100` / `60` | أقصى حجم بعد فك الضغط لكل الملف ولأكبر جزء فيه. |
| `SUBMISSION_PREVIEW_MAX_PDF_MB` | `60` | أكبر PDF ناتج. |
| `SUBMISSION_PREVIEW_MAX_IN_FLIGHT` | `20` | أقصى تحويلات منتظرة أو جارية معًا؛ الزائد يرى «الخادم مشغول» (503). `0` = بلا حد. |
| `SUBMISSION_PREVIEW_PRUNE_DAYS` | `30` | المعاينات غير المفتوحة هذه المدة تُحذف (وتُبنى من جديد عند الطلب). |

## 5. العزل (مطلوب في الإنتاج)

ملف الطالب مدخل غير موثوق، والتطبيق لا يستطيع بنفسه منع LibreOffice من الوصول إلى الشبكة أو إلى ملفات الخادم. لذلك **في بيئة `production` تبقى الميزة مطفأة** ما لم يُضبط `SUBMISSION_PREVIEW_WRAPPER` أو `SUBMISSION_PREVIEW_ISOLATION_CONFIRMED=true`. ما يفعله التطبيق بنفسه:

- ينسخ الملف إلى مجلد مؤقت خاص ويتحقق من محتواه الفعلي (OOXML سليم، بلا ماكرو ولا ActiveX ولا كائنات مضمّنة، بلا ارتباطات خارجية غير الروابط النصية، بلا `DOCTYPE`/`ENTITY` في أي جزء XML، بلا حقول `INCLUDEPICTURE/INCLUDETEXT/LINK/DDE` ولا `altChunk`، وبحدود لحجم الفك).
- يشغّل `soffice` كمصفوفة وسائط (بلا shell) ببيئة منزوعة من كل الأسرار (APP_KEY، DB_*، مفاتيح الدفع والسحابة...)، وبملف تعريف خاص بالمهمة تُعطَّل فيه الماكرو، وبمهلة صارمة، ثم يقتل أي عملية بقيت من المهمة.
- يحذف المجلد المؤقت بعد النجاح أو الفشل.

والذي يجب أن يوفره الخادم (اختر واحدًا):

**أ) bubblewrap + prlimit عبر `SUBMISSION_PREVIEW_WRAPPER`** (مثال، يُعدَّل بحسب مسارات الخادم ويُختبر بالأمر في 7):

```
SUBMISSION_PREVIEW_WRAPPER="prlimit --as=3000000000 --cpu=120 --nproc=200 -- bwrap --unshare-all --die-with-parent --new-session --ro-bind /usr /usr --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc/fonts /etc/fonts --ro-bind /usr/share/fonts /usr/share/fonts --proc /proc --dev /dev --bind {workdir} {workdir}"
```

`--unshare-all` يعزل الشبكة، و`--ro-bind` يجعل بقية النظام للقراءة فقط ولا يتضمن `.env` ولا `storage` ولا مقبس قاعدة البيانات، و`--die-with-parent` يقتل LibreOffice إن مات العامل.

**ب) وحدة systemd لعامل الطابور** (مع `SUBMISSION_PREVIEW_ISOLATION_CONFIRMED=true`): مستخدم مخصص، `PrivateNetwork=yes` (يعزل الشبكة لكل عمليات العامل، فاحرص أن عامل الطابور المخصص للمعاينة لا يحتاج قاعدة البيانات عبر TCP، أو استعمل الخيار أ)، `ProtectSystem=strict`, `ReadWritePaths=<storage>`, `MemoryMax=3G`, `CPUQuota`, `RuntimeMaxSec`.

**توصية الطابور**: استعمل طابورًا مخصصًا وعاملًا مستقلًا بعدد محدود (مثلًا عامل واحد أو اثنان) حتى لا تؤخر التحويلات الطويلة الإيميلات والإشعارات:

```
SUBMISSION_PREVIEW_QUEUE=previews
php artisan queue:work --queue=previews --max-jobs=200 --timeout=200 --tries=1
```

## 6. التنظيف

- المهمة تحذف مجلدها المؤقت دائمًا؛ ما بقي من عامل قُتل يحذفه `submissions:prune-previews` (يوميًا 03:40 عبر الجدولة، `schedule:run` مطلوب).
- نفس الأمر يحذف المعاينات التي لم تُفتح `SUBMISSION_PREVIEW_PRUNE_DAYS` يومًا، والمعاينات الفاشلة بعد يوم.

## 7. التحقق قبل النشر (وبعد أي تغيير في LibreOffice أو الخطوط أو العزل)

شغّله بالمستخدم نفسه ونفس الإعدادات التي يعمل بها عامل الطابور:

```bash
php artisan submissions:check-preview-converter
```

يعرض المسار والعزل والطابور، ثم يبني مستندًا عربيًا صغيرًا ويحوّله بالطريقة نفسها التي يحوّل بها العامل، ويطبع `OK` مع الحجم والزمن. ثم افحص يدويًا:

1. افتح مستند Word عربيًا حقيقيًا (عدة صفحات، جدول، صورة) في نافذة المراجعة وقارن شكله بالأصل: اتجاه RTL، اتصال الحروف، ترتيب أعمدة الجدول، الصورة، الترقيم.
2. افتح الملف مرتين بالتزامن: يجب أن يبقى صف واحد في `submission_document_previews` ومهمة واحدة.
3. افتح ملفًا تالفًا ومحميًا بكلمة مرور: رسالة عربية واضحة وزر «تنزيل الأصل».
4. بعد المهلة: `ps aux | grep -i soffice` لا يُظهر عمليات متبقية.
5. من حساب مدرب دورة أخرى: `403` على المعاينة والتنزيل حتى بعد وجود الـPDF.
6. للتأكد من العزل: من داخل نفس الغلاف (`bwrap ... curl https://example.com` و`cat .env`) يجب أن يفشلا.

## 8. استكشاف الأعطال

| العَرَض | السبب المحتمل |
|---|---|
| تبقى «جارٍ تجهيز المعاينة…» ثم «تأخّر تجهيز المعاينة» | لا عامل طابور على الطابور المضبوط، أو العامل مشغول. افحص `jobs` و`failed_jobs` وسجل العامل. |
| «معاينة ملفات Word غير متاحة حاليًا على الخادم» (503) | `SUBMISSION_PREVIEW_SOFFICE` فارغ/خاطئ، أو الإنتاج بلا عزل مضبوط. شغّل أمر التحقق. |
| «الخادم مشغول بتجهيز معاينات أخرى» (503) | بلغ `MAX_IN_FLIGHT`. يخف تلقائيًا؛ زد العمال أو الحد إن تكرر. |
| الحروف العربية مربعات أو منفصلة | خطوط عربية ناقصة (`fc-list :lang=ar`). |
| فشل `CONVERSION_FAILED` متكرر | سجل العامل (`Word preview: the converter produced no PDF`) يحوي رمز الخروج وجزءًا من stderr. |
