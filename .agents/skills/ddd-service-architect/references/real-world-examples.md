# Примеры реальных проектов, спроектированных по DDD

Примеры того, как скилл может спроектировать архитектуру для различных типов проектов.

---

## 📱 Пример 1: Платформа доставки (Delivery Platform - как Яндекс.Еда, Uber Eats)

### ТЗ клиента:
```
- Ресторан размещает блюда
- Клиент делает заказ
- Курьер доставляет заказ
- Система отслеживает статус доставки
- Рейтинги ресторана и курьера
- Интеграция с платежной системой
```

### Выходная архитектура (Модульный монолит):

```
delivery-platform/
├── restaurant-module/          ← Context 1
│   ├── domain/
│   │   ├── Restaurant.java (Aggregate Root)
│   │   ├── Dish.java (Entity)
│   │   ├── Menu.java (Value Object)
│   │   ├── RestaurantRepository.java
│   │   └── RestaurantService.java
│   ├── application/
│   │   ├── CreateRestaurantService.java
│   │   ├── AddDishService.java
│   │   └── GetMenuService.java
│   └── infrastructure/
│       └── RestaurantController.java
│
├── order-module/               ← Context 2
│   ├── domain/
│   │   ├── Order.java (Aggregate Root)
│   │   ├── OrderItem.java (Entity)
│   │   ├── OrderStatus.java (Value Object)
│   │   ├── OrderRepository.java
│   │   └── OrderService.java
│   ├── application/
│   │   ├── CreateOrderService.java
│   │   └── UpdateOrderStatusService.java
│   └── infrastructure/
│       └── OrderController.java
│
├── delivery-module/            ← Context 3
│   ├── domain/
│   │   ├── Delivery.java (Aggregate Root)
│   │   ├── Route.java (Entity)
│   │   ├── DeliveryStatus.java (Value Object)
│   │   ├── Location.java (Value Object)
│   │   ├── DeliveryRepository.java
│   │   └── DeliveryService.java
│   ├── application/
│   │   ├── CreateDeliveryService.java
│   │   ├── AssignCourierService.java
│   │   └── TrackDeliveryService.java
│   └── infrastructure/
│       ├── DeliveryController.java
│       └── GoogleMapsAdapter.java (интеграция)
│
├── courier-module/             ← Context 4
│   ├── domain/
│   │   ├── Courier.java (Aggregate Root)
│   │   ├── CourierStatus.java (Value Object)
│   │   ├── Location.java (Value Object)
│   │   ├── CourierRepository.java
│   │   └── CourierService.java
│   ├── application/
│   │   ├── RegisterCourierService.java
│   │   ├── UpdateLocationService.java
│   │   └── GetAvailableCouriersService.java
│   └── infrastructure/
│       └── CourierController.java
│
├── payment-module/             ← Context 5
│   ├── domain/
│   │   ├── Payment.java (Aggregate Root)
│   │   ├── PaymentStatus.java (Value Object)
│   │   ├── PaymentMethod.java (Value Object)
│   │   ├── PaymentRepository.java
│   │   └── PaymentService.java
│   ├── application/
│   │   └── ProcessPaymentService.java
│   └── infrastructure/
│       ├── PaymentController.java
│       └── StripeAdapter.java (интеграция)
│
├── rating-module/              ← Context 6
│   ├── domain/
│   │   ├── RestaurantRating.java (Aggregate Root)
│   │   ├── CourierRating.java (Aggregate Root)
│   │   ├── Review.java (Entity)
│   │   ├── Star.java (Value Object)
│   │   ├── RatingRepository.java
│   │   └── RatingService.java
│   └── application/
│       ├── LeaveReviewService.java
│       └── GetRestaurantRatingService.java
│
└── shared-kernel/
    ├── Money.java
    ├── UserId.java
    ├── Location.java
    └── DomainEvent.java
```

### Граничные контексты (Bounded Contexts):

```
1. RestaurantManagement
   - Aggregate Root: Restaurant
   - Ответственность: управление ресторанами, меню, блюдами
   - Зависит от: PaymentService (для оплаты комиссии)

2. OrderManagement
   - Aggregate Root: Order
   - Ответственность: создание и управление заказами
   - Зависит от: RestaurantManagement (меню), PaymentService (оплата), DeliveryService

3. DeliveryCoordination
   - Aggregate Root: Delivery
   - Ответственность: маршруты доставки, отслеживание
   - Зависит от: CourierService (поиск курьера), OrderManagement (данные заказа)

4. CourierManagement
   - Aggregate Root: Courier
   - Ответственность: управление курьерами, их статусом, локацией
   - Зависит от: DeliveryService (получение доставок)

5. PaymentProcessing
   - Aggregate Root: Payment
   - Ответственность: обработка платежей
   - Зависит от: ExternalPaymentGateway (Stripe, PayPal)

6. RatingAndReview
   - Aggregate Root: RestaurantRating, CourierRating
   - Ответственность: оценки и отзывы
   - Зависит от: OrderManagement (какие заказы завершены)
```

### Диаграмма взаимодействия:

```mermaid
graph LR
    subgraph Client["👥 Внешние системы"]
        MobileApp["📱 Mobile App"]
        RestAPI["🔌 External APIs"]
    end
    
    subgraph Core["🍕 Delivery Platform"]
        Restaurant["🏪 Restaurant Management<br/>(Aggregate: Restaurant)"]
        Order["📦 Order Management<br/>(Aggregate: Order)"]
        Delivery["🚚 Delivery Coordination<br/>(Aggregate: Delivery)"]
        Courier["👤 Courier Management<br/>(Aggregate: Courier)"]
        Payment["💳 Payment Processing<br/>(Aggregate: Payment)"]
        Rating["⭐ Rating & Review<br/>(Aggregate: Rating)"]
    end
    
    MobileApp -->|REST API| Restaurant
    MobileApp -->|REST API| Order
    MobileApp -->|REST API| Delivery
    MobileApp -->|REST API| Courier
    
    Order -->|Query Menu| Restaurant
    Order -->|Process Payment| Payment
    Order -->|Create Delivery| Delivery
    
    Delivery -->|Find Courier| Courier
    Delivery -->|Update Status| Order
    
    Rating -->|Get Order Info| Order
    Rating -->|Get Courier Info| Courier
    Rating -->|Get Restaurant Info| Restaurant
    
    Payment -->|Charge Card| RestAPI
    
    style Restaurant fill:#FFB81C,stroke:#333,color:#000
    style Order fill:#4A90E2,stroke:#333,color:#fff
    style Delivery fill:#7ED321,stroke:#333,color:#000
    style Courier fill:#F5A623,stroke:#333,color:#000
    style Payment fill:#BD10E0,stroke:#333,color:#fff
    style Rating fill:#50E3C2,stroke:#333,color:#000
```

### Примеры API:

```bash
# Создать заказ
POST /api/v1/orders
{
    "customerId": "123",
    "restaurantId": "456",
    "items": [
        {"dishId": "789", "quantity": 2},
        {"dishId": "790", "quantity": 1}
    ]
}

Ответ:
{
    "orderId": "order_12345",
    "status": "PENDING",
    "totalAmount": "450.00",
    "currency": "RUB",
    "createdAt": "2026-08-04T10:30:00Z"
}

# Получить статус доставки
GET /api/v1/deliveries/delivery_12345/track

Ответ:
{
    "deliveryId": "delivery_12345",
    "status": "IN_TRANSIT",
    "courierLocation": {
        "latitude": 55.7558,
        "longitude": 37.6173
    },
    "estimatedTime": "10 мин"
}

# Оставить отзыв
POST /api/v1/ratings
{
    "orderId": "order_12345",
    "targetType": "RESTAURANT",
    "stars": 5,
    "comment": "Отличная пицца!"
}
```

---

## 🏦 Пример 2: Платформа финтеха (Fintech - как Сбербанк, Яндекс.Касса)

### ТЗ клиента:
```
- Клиент открывает счет
- Переводы между счетами
- Платежи третьим лицам
- Кредиты и займы
- История транзакций
- Интеграция с внешними банками
- Compliance и KYC (Know Your Customer)
```

### Выходная архитектура (Микросервисы):

```
fintech-platform/
├── account-service/            ← Микросервис 1
│   ├── domain/
│   │   ├── Account.java (Aggregate Root)
│   │   ├── Balance.java (Value Object)
│   │   ├── AccountType.java (Enum)
│   │   ├── AccountRepository.java
│   │   └── AccountService.java
│   ├── application/
│   │   ├── OpenAccountService.java
│   │   ├── CloseAccountService.java
│   │   └── GetAccountService.java
│   └── infrastructure/
│       ├── AccountController.java
│       └── AccountRepositorySQL.java
│
├── transaction-service/        ← Микросервис 2
│   ├── domain/
│   │   ├── Transaction.java (Aggregate Root)
│   │   ├── Money.java (Value Object)
│   │   ├── TransactionStatus.java (Enum)
│   │   ├── TransactionRepository.java
│   │   └── TransactionProcessor.java
│   ├── application/
│   │   ├── TransferMoneyService.java
│   │   ├── PayThirdPartyService.java
│   │   └── GetTransactionHistoryService.java
│   └── infrastructure/
│       ├── TransactionController.java
│       ├── TransactionRepositorySQL.java
│       └── BankingIntegrationAdapter.java
│
├── credit-service/             ← Микросервис 3
│   ├── domain/
│   │   ├── Loan.java (Aggregate Root)
│   │   ├── LoanTerm.java (Value Object)
│   │   ├── InterestRate.java (Value Object)
│   │   ├── LoanStatus.java (Enum)
│   │   ├── LoanRepository.java
│   │   └── CreditCalculator.java
│   ├── application/
│   │   ├── ApplyForLoanService.java
│   │   ├── ApproveLoanService.java
│   │   └── GetLoanStatusService.java
│   └── infrastructure/
│       ├── LoanController.java
│       └── LoanRepositorySQL.java
│
├── kyc-service/                ← Микросервис 4
│   ├── domain/
│   │   ├── KYCVerification.java (Aggregate Root)
│   │   ├── VerificationStatus.java (Enum)
│   │   ├── Document.java (Entity)
│   │   ├── KYCRepository.java
│   │   └── VerificationService.java
│   ├── application/
│   │   ├── VerifyIdentityService.java
│   │   ├── UploadDocumentService.java
│   │   └── GetVerificationStatusService.java
│   └── infrastructure/
│       ├── KYCController.java
│       └── DocumentStorageAdapter.java
│
├── notification-service/       ← Микросервис 5
│   ├── domain/
│   │   ├── Notification.java (Aggregate Root)
│   │   ├── NotificationType.java (Enum)
│   │   └── NotificationRepository.java
│   ├── application/
│   │   └── SendNotificationService.java
│   └── infrastructure/
│       ├── EmailAdapter.java
│       ├── SMSAdapter.java
│       └── PushNotificationAdapter.java
│
├── message-broker/             ← RabbitMQ / Kafka
│   └── events/
│       ├── AccountOpened.event
│       ├── TransactionCreated.event
│       ├── LoanApproved.event
│       ├── KYCCompleted.event
│       └── NotificationSent.event
│
└── api-gateway/
    ├── AuthenticationMiddleware.java
    ├── RateLimitingMiddleware.java
    └── RequestRouter.java
```

### Асинхронный flow (Event-Driven):

```
1. Клиент открывает счет
   AccountService → publish "AccountOpened" event
                         ↓
   KYCService слушает → запускает KYC процесс
   NotificationService слушает → отправляет приветственное письмо

2. Клиент делает транзакцию
   TransactionService → publish "TransactionCreated" event
                             ↓
   AccountService слушает → обновляет баланс
   NotificationService слушает → отправляет SMS
   AnalyticsService слушает → собирает метрики

3. Клиент подает заявку на кредит
   CreditService → publish "LoanApplicationCreated" event
                        ↓
   KYCService слушает → проверяет документы
   NotificationService слушает → отправляет статус
   CreditService слушает → если KYC passed → одобряет кредит
   TransactionService слушает → переводит средства на счет
```

### Примеры API:

```bash
# Открыть счет
POST /api/v1/accounts
{
    "accountType": "CHECKING",
    "currency": "RUB"
}

Ответ:
{
    "accountId": "acc_123",
    "status": "PENDING_VERIFICATION",
    "currency": "RUB"
}

# Сделать перевод
POST /api/v1/transactions/transfer
{
    "fromAccountId": "acc_123",
    "toAccountId": "acc_456",
    "amount": "1000.00",
    "currency": "RUB"
}

Ответ:
{
    "transactionId": "txn_789",
    "status": "PENDING",
    "amount": "1000.00",
    "createdAt": "2026-08-04T10:30:00Z"
}

# Подать заявку на кредит
POST /api/v1/loans/apply
{
    "accountId": "acc_123",
    "loanAmount": "50000.00",
    "termMonths": 12
}

Ответ:
{
    "loanId": "loan_111",
    "status": "UNDER_REVIEW",
    "approvalEstimate": "48 hours"
}
```

---

## 🎓 Пример 3: LMS платформа (Learning Management System)

### ТЗ клиента:
```
- Преподаватель создает курсы с лекциями
- Студент регистрируется на курс
- Студент проходит уроки и задания
- Система оценивает выполненные задания
- Сертификат при завершении курса
- Рейтинг преподавателя
```

### Выходная архитектура (Модульный монолит):

```
learning-platform/
├── course-module/
│   ├── domain/
│   │   ├── Course.java (Aggregate Root)
│   │   ├── Lesson.java (Entity)
│   │   ├── CourseStatus.java (Enum)
│   │   ├── CourseRepository.java
│   │   └── CourseService.java
│
├── enrollment-module/
│   ├── domain/
│   │   ├── Enrollment.java (Aggregate Root)
│   │   ├── Progress.java (Entity)
│   │   ├── EnrollmentStatus.java (Enum)
│   │   ├── EnrollmentRepository.java
│   │   └── EnrollmentService.java
│
├── assignment-module/
│   ├── domain/
│   │   ├── Assignment.java (Aggregate Root)
│   │   ├── Submission.java (Entity)
│   │   ├── Grade.java (Value Object)
│   │   ├── AssignmentRepository.java
│   │   └── GradingService.java
│
├── certificate-module/
│   ├── domain/
│   │   ├── Certificate.java (Aggregate Root)
│   │   ├── CertificateTemplate.java (Value Object)
│   │   ├── CertificateRepository.java
│   │   └── CertificateGeneratorService.java
│
├── rating-module/
│   ├── domain/
│   │   ├── InstructorRating.java (Aggregate Root)
│   │   ├── Review.java (Entity)
│   │   ├── Star.java (Value Object)
│   │   ├── RatingRepository.java
│   │   └── RatingService.java
│
└── shared-kernel/
    ├── UserId.java
    ├── CourseId.java
    └── DomainEvent.java
```

---

## 📊 Сводная таблица примеров

| Проект | Тип архитектуры | Кол-во контекстов | Интеграции | Рекомендуемо для |
|--------|-----------------|-------------------|-----------|------------------|
| Delivery Platform | Модульный монолит | 6 | GPS, Payment | Стартап, растущие системы |
| Fintech Platform | Микросервисы | 5 | Banking API, KYC | Масштабные системы, несколько команд |
| LMS Platform | Модульный монолит | 5 | CMS, Email | Средние системы, одна-две команды |

---

**Версия:** 1.0
**Автор:** Real World Examples Guide
