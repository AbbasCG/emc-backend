# تكامل EMC × LifeOS — المرحلة E1: أساس قاعدة البيانات

يغطي هذا المستند ما تضمنه المرحلة E1 وما لا تضمنه، وما يجب على المراحل التالية الالتزام به.
المرجع: العقد `EMC_INTEGRATION_V2_FINAL` والتصميم المعتمد.

## 1. نطاق E1

- **ما تضيفه E1:**
  - خمسة جداول: `lifeos_connections`، و`lifeos_ticket_states`، و`lifeos_assignment_cycles`، و`lifeos_delivery_streams`، و`lifeos_outbox`.
  - Models وEnums وCasts في `App\Integrations\LifeOs`.
  - `config/lifeos.php`: التكامل معطّل افتراضيًا، وقائمة المستخدمين المسموح لهم فارغة، و`life.softbuild.nl` هو المضيف الوحيد المسموح.
- **ما لا تتضمنه E1:**
  - التقاط الأحداث (Observers).
  - أي طلب HTTP.
  - إنشاء اتصال.
  - أي كود يكتب في هذه الجداول خارج الاختبارات.

## 2. ضمان تزايد `version` و`generation`

### ما تفرضه قاعدة البيانات في E1، وهو غير كافٍ وحده

- **قيود CHECK (على MySQL فقط):**
  - حدود القيم: `version` من 1 إلى 2^53−1، و`generation ≥ 1`.
  - `confirmed_version ≤ required_version`.
- **قيود unique:**
  - `lifeos_outbox(event_id)`.
  - `lifeos_outbox(stream_id, version)`: لا يتكرر إصدار داخل التيار نفسه.
- **لا Mass Assignment:** كل نماذج LifeOS محمية بالكامل (`$guarded = ['*']`).

قيد CHECK يفحص القيم الجديدة لصف واحد فقط. لا يقارن القيمة الجديدة بالقديمة، ولا يرى المعاملات المتزامنة. لذلك **لا يمنع**:

- إنقاص `version` أو `generation` أو `required_version` أو `confirmed_version` بتحديث خاطئ.
- معاملتين متزامنتين تقرآن القيمة نفسها ثم تكتبان القيمة نفسها مضافًا إليها 1. النتيجة إصدار مكرر أو مفقود.

لم نستخدم Triggers في E1. إنشاء Trigger مع تفعيل binlog قد يتطلب صلاحيات إضافية، مثل `SUPER` أو `log_bin_trust_function_creators`، ولم يُتحقق من ذلك على الإنتاج. لذلك يقع الضمان على الكود في E2، كما يلي.

### التزامات إلزامية على E2

1. **تخصيص `version`** يجري داخل المعاملة نفسها التي تغيّر التذكرة وتكتب صفوف الـoutbox:
   - أنشئ صف الحالة إن لم يوجد بـ`insertOrIgnore`، وهو آمن بفضل unique على `ticket_id`.
   - `SELECT … FROM lifeos_ticket_states WHERE ticket_id = ? FOR UPDATE`.
   - `UPDATE lifeos_ticket_states SET version = version + 1 WHERE id = ? AND version = :read`، وتحقق من أن الصفوف المتأثرة = 1. إن لم تكن، تفشل المعاملة.
   - لا تحسب `version` من قراءة غير مقفلة، ولا تأخذها من مدخلات الطلب أبدًا.
2. **رفع `generation`** بتحديث شرطي ذرّي:
   - `UPDATE lifeos_connections SET generation = generation + 1, … WHERE id = ? AND generation = :expected`، والصفوف المتأثرة = 1.
3. **`required_version` و`confirmed_version`** لا يُحدَّثان إلا صعودًا بتحديث شرطي، مثل:
   - `SET confirmed_version = GREATEST(confirmed_version, :v) WHERE id = ? AND :v <= required_version`
   - أو `WHERE … AND confirmed_version < :v`.
4. **Lease التيار وClaim الـoutbox** يُكتسبان بتحديث شرطي واحد يتضمن الـtoken الجديد ووقت الانتهاء و`connection_generation`/`leased_generation` الحالي. يُرسَل الصف فقط إذا طابق `connection_generation` قيمة `generation` الحالية.
5. **لا معاملة مفتوحة أثناء HTTP:**
   - يُقرأ الصف ويُكتسب الـclaim ثم تُغلق المعاملة.
   - يُرسَل الطلب.
   - تُسجَّل النتيجة في معاملة جديدة بشرط بقاء الـclaim token نفسه.
6. **الكتابة عبر طرق داخلية صريحة فقط**، تستخدم `forceFill` أو تحديثًا شرطيًا، مثل `allocateVersion()` و`bumpGeneration()` و`claim()` و`markConfirmed()`. لا تستخدم `fill()` أو `create($request->…)`.

### اختبارات تزامن إلزامية في E2 على MySQL حقيقي

تُشغَّل على MySQL 8.0 بإعدادات الإنتاج، وبعمليتين أو اتصالين مستقلين على الأقل، لا على SQLite:

- **تخصيص متوازٍ لإصدارات التذكرة نفسها:** إصدارات متتالية دون تكرار ودون فجوات، ولا يتكرر `(stream_id, version)`.
- **رفع `generation` أثناء claim صف قديم:** لا يُرسَل الصف القديم، ويُعلَّم بالحالة المناسبة.
- **تأكيد متأخر بإصدار أقدم** بعد تأكيد إصدار أحدث: لا ينقص `confirmed_version`.
- **انتهاء lease بسبب تعطل worker:** يستولي worker آخر بأمان، ولا يُرسَل الحدث مرتين بالترتيب الخاطئ.
- **سلوك `innodb_lock_wait_timeout = 50` وdeadlock:** إعادة محاولة محدودة دون فقدان أحداث.

لا يُعتبر E2 مكتملًا دون نجاح هذه الاختبارات.

## 3. فشل الـMigration على MySQL

DDL في MySQL **ليس معاملاتيًا**: كل `CREATE TABLE` أو `ALTER TABLE` يُثبَّت فورًا (implicit commit). لا يوجد Rollback ذرّي.

### السلوك المطبَّق: تنظيف تعويضي

- إذا فشلت أي خطوة في `up()`، يحذف الـmigration بالترتيب العكسي **الجداول التي أنشأها في هذا التشغيل فقط**. يشمل ذلك:
  - إنشاء جدول.
  - `ALTER` لاحق لفهرس أو مفتاح أجنبي داخل تعريف الجدول نفسه.
  - إضافة أحد قيود CHECK.
- حذف الجداول يحذف معها فهارسها ومفاتيحها الأجنبية وقيود CHECK. ثم يُعاد رمي الخطأ.
- يُسجَّل الجدول في القائمة **قبل** إنشائه، فيُنظَّف حتى لو فشل `ALTER` لاحق في التعريف نفسه.
- الجدول الموجود مسبقًا بالاسم نفسه لا يُسجَّل، فلا يُحذف أبدًا.
- لا يُسجَّل الـmigration في جدول `migrations`، وإعادة التشغيل تبدأ من حالة نظيفة.

### ما اختُبر على MySQL 8.0.46 حقيقي

اختبار `LifeOsMigrationFailureTest` يحقن الفشل بتعارض أسماء على مستوى الـschema، دون تعديل كود الـmigration:

| السيناريو | الخطأ | النتيجة |
|---|---|---|
| فشل آخر قيد CHECK، بعد إنشاء الجداول الخمسة و36 قيدًا | 3822 | لا جداول LifeOS متبقية، ولا قيود، ولا تسجيل. إعادة المحاولة والسبب قائم تفشل بالطريقة النظيفة نفسها. بعد إزالة السبب تنجح، مع 5 جداول و37 قيدًا |
| فشل `ALTER` المفتاح الأجنبي المركّب بعد `CREATE TABLE lifeos_outbox` | 1826 | تنظيف كامل، ثم إعادة المحاولة تنجح |
| جدول موجود مسبقًا باسم `lifeos_delivery_streams` | 1050 | تُحذف الجداول الثلاثة التي أُنشئت قبله، ويبقى الجدول الموجود وبياناته كما هي. إعادة المحاولة تنجح بعد إزالته |

### حدود التنظيف

- **إذا توقفت العملية نفسها أثناء الـmigration**، مثل `kill` أو انقطاع الاتصال أو نفاد الذاكرة، فلن يعمل التنظيف، وقد تبقى جداول جزئية. المعالجة اليدوية:
  1. تأكد أن `2026_12_04_000001_create_lifeos_integration_tables` **غير مسجّل** في `migrations`.
  2. احذف جداول `lifeos_*` فقط، بالترتيب: `lifeos_outbox`، `lifeos_delivery_streams`، `lifeos_assignment_cycles`، `lifeos_ticket_states`، `lifeos_connections`.
  3. أعد التشغيل.
- **عند النشر:** إنشاء مفاتيح أجنبية تشير إلى `users` و`tickets` يأخذ metadata lock على هذين الجدولين، فالأفضل التشغيل في وقت هادئ.

## 4. سياسة Mass Assignment

كل نماذج LifeOS تستخدم `$guarded = ['*']`. أي `fill()` أو `create([...])` أو `update([...])` يرمي `MassAssignmentException` بدل تجاهل الحقول بصمت. التعديل يجري فقط عبر طرق داخلية صريحة في E2 وما بعدها (§2). أما الاختبارات، فتستخدم Fixtures غير محمية (`Model::unguard`) داخل الاختبار فقط.

### ما يبقى متاحًا للكود الداخلي في E2 (مُختبَر)

اختبار `test_internal_write_paths_still_work_under_full_guard` يثبت أن الحماية الكاملة لا تعيق المسارات التي يحتاجها E2:

- `insertOrIgnore` لإنشاء صف حالة التذكرة دون تكرار.
- `UPDATE … WHERE version = :read` (تحديث شرطي ذرّي)، و`increment`.
- `forceCreate` و`forceFill`، مباشرة أو عبر علاقة مثل `$connection->streams()->forceCreate([...])`.

أما المساعدات التي تمر عبر `fill()`، مثل `create` و`firstOrCreate` و`updateOrCreate` و`update([...])`، فتُرفض عمدًا. يجب أن يستخدم E2 بدائلها الصريحة.

### قواعد `forceFill` و`forceCreate`

`forceFill` يتجاوز الحماية، لذلك:

1. **لا يُمرَّر إليه أبدًا** `$request->all()` أو `$request->validated()` أو `$request->input(...)`، ولا أي مصفوفة قادمة من خارج النظام، ومنها ردود LifeOS.
2. يُستدعى فقط داخل طرق داخلية في `App\Integrations\LifeOs`. هذه الطرق تأخذ **معاملات مُسمّاة ومُنمَّطة**، وتبني المصفوفة بنفسها بمفاتيح ثابتة في الكود، مثل `markConfirmed(OutboxEvent $e, int $appliedVersion)` لا `update(array $data)`.
3. Controllers وForm Requests لا تكتب في نماذج LifeOS مباشرة، بل تستدعي تلك الطرق الداخلية.
4. القيم القادمة من LifeOS (`applied_version`، أكواد الأخطاء، `owner_ref`) تُتحقَّق من صيغتها ونطاقها قبل تمريرها كمعاملات مُنمَّطة.
5. مراجعة كود E2 تتحقق من هذه القواعد، ويضاف اختبار يمرّر حقولًا إضافية غير متوقعة في الطلب ويؤكد أنها لا تصل إلى قاعدة البيانات. الفحص النصي للكود وحده لا يكفي دليلًا.
