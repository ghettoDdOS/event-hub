# Словарь терминов Domain-Driven Design

Используй этот словарь как справочник при работе со скиллом и при обсуждении архитектуры с разработчиками.

---

## 🎯 Стратегические паттерны

### Bounded Context (Граничный контекст)
**Определение:** Граница, в пределах которой единый язык, единая модель данных и единая ответственность имеют смысл.

**Пример:**
```
OrderManagement контекст: знает про "Заказ", "Товар", "Доставку"
PaymentProcessing контекст: знает про "Платеж", "Транзакцию", "Реквизиты"

У них разные определения "Статуса", "Суммы" — они живут в разных контекстах
```

**Практика:** Каждый контекст может быть отдельным микросервисом, модулем в монолите или пакетом в коде.

---

### Context Mapping (Карта контекстов)
**Определение:** Визуализация и документирование взаимодействия между Bounded Contexts.

**Типы отношений между контекстами:**

1. **Upstream / Downstream** — один контекст зависит от другого
   ```
   PaymentGateway (Upstream) → PaymentService (Downstream)
   ```

2. **Partnership** — контексты работают вместе
   ```
   OrderService ↔ InventoryService
   ```

3. **Shared Kernel** — контексты делят общий код
   ```
   OrderService ∩ InvoiceService (оба знают про "Money")
   ```

---

### Ubiquitous Language (Единый язык)
**Определение:** Общий словарь, который используют бизнес и разработка для описания домена.

**Пример:**
```
❌ НЕПРАВИЛЬНО:
- Бизнес: "заказ"
- Разработчик: "UserRequest"
- БД: "transaction"

✅ ПРАВИЛЬНО:
- Бизнес: "заказ"
- Разработчик: "Order"
- БД: таблица "orders"
```

**Практика:** Единый язык живет в доменной модели (классы, методы, константы) и документации.

---

## 🏗️ Тактические паттерны (Блоки архитектуры)

### Entity (Сущность)
**Определение:** Объект с уникальным идентификатором, который может изменяться, но остается «тем же самым» объектом.

**Характеристики:**
- Имеет уникальный ID (например, OrderId = 123)
- Может изменяться (например, статус заказа с PENDING на PAID)
- Определяется идентификатором, а не атрибутами
- Обычно отражает что-то из реального мира (заказ, пользователь, платеж)

**Примеры:**
```java
class Order {
    OrderId id;        // УНИКАЛЬНЫЙ ИДЕНТИФИКАТОР
    UserId userId;
    OrderStatus status; // МОЖЕТ ИЗМЕНЯТЬСЯ
    Money totalAmount;
    
    void markAsPaid() { // Поведение, связанное с Order
        this.status = OrderStatus.PAID;
    }
}

class User {
    UserId id;         // УНИКАЛЬНЫЙ ИДЕНТИФИКАТОР
    String name;
    String email;      // МОЖЕТ ИЗМЕНЯТЬСЯ
}
```

---

### Value Object (Объект-значение)
**Определение:** Объект БЕЗ уникального идентификатора, определяемый своими атрибутами. Immutable (неизменяем).

**Характеристики:**
- БЕЗ собственного ID
- Immutable — не меняется после создания
- Два Value Object'а с одинаковыми атрибутами = равны
- Часто используется для обогащения Entity'й

**Примеры:**
```java
class Money {
    BigDecimal amount;  // Не может меняться
    Currency currency;  // Не может меняться
    
    // ✅ Вместо изменения создаем новый объект
    Money add(Money other) {
        return new Money(
            this.amount.add(other.amount),
            this.currency
        );
    }
}

class Address {
    String street;
    String city;
    String zipCode;
    // Это значение, не сущность
}

class OrderStatus {
    enum Value { PENDING, PAID, SHIPPED, DELIVERED }
    // Это значение, не сущность
}
```

---

### Aggregate / Aggregate Root (Агрегат / Корень агрегата)
**Определение:** Группа связанных Entity'й и Value Object'ов, которыми управляет один Aggregate Root для обеспечения согласованности данных.

**Характеристики:**
- Aggregate Root — входная точка для всех операций с агрегатом
- Внутренние Entity'ы (child entities) доступны только через Aggregate Root
- Гарантирует инвариантность всех объектов внутри
- Имеет четкие границы

**Пример:**
```java
class Order { // ← Aggregate Root
    OrderId id;
    UserId userId;
    List<LineItem> items;        // ← Child Entity
    ShippingAddress address;     // ← Value Object
    OrderStatus status;          // ← Value Object
    
    // Операции только через Order
    void addLineItem(LineItem item) {
        if (items.size() >= 100) throw new Exception("Слишком много товаров");
        items.add(item);
    }
    
    void ship() {
        if (status != OrderStatus.PAID) throw new Exception("Заказ не оплачен");
        this.status = OrderStatus.SHIPPED;
    }
}

class LineItem { // ← Child Entity, существует только внутри Order
    LineItemId id;
    ProductId productId;
    int quantity;
}
```

---

### Repository (Хранилище)
**Определение:** Интерфейс для сохранения и получения Aggregate Root'ов из "хранилища" (БД).

**Характеристики:**
- Работает с Aggregate Root'ами, а не с отдельными Entity'ями
- Скрывает детали реализации (может быть БД, кэш, API)
- Интерфейс находится в Domain слое, реализация в Infrastructure слое

**Пример:**
```java
// Domain слой
interface OrderRepository {
    Order findById(OrderId id);
    void save(Order order);      // Сохраняет весь агрегат
    void delete(OrderId id);
    List<Order> findByUserId(UserId userId);
}

// Infrastructure слой
class OrderRepositorySQL implements OrderRepository {
    void save(Order order) {
        // SQL для сохранения Order И LineItem'ов
        connection.execute("INSERT INTO orders ...");
        for (LineItem item : order.getItems()) {
            connection.execute("INSERT INTO line_items ...");
        }
    }
}
```

---

### Domain Service (Доменный сервис)
**Определение:** Бизнес-логика, которая не принадлежит конкретной Entity.

**Когда использовать:**
- Операция задействует несколько Aggregate Root'ов
- Логика не специфична для одной Entity
- Нужна интеграция с внешней системой

**Пример:**
```java
class PaymentProcessor { // ← Domain Service
    OrderRepository orderRepository;
    ExternalPaymentGateway paymentGateway;
    
    void processOrderPayment(OrderId orderId) {
        Order order = orderRepository.findById(orderId);
        
        // Логика, не специфичная для Order
        boolean success = paymentGateway.charge(
            order.getTotalAmount(),
            order.getPaymentMethod()
        );
        
        if (success) {
            order.markAsPaid();
            orderRepository.save(order);
        }
    }
}
```

---

### Domain Event (Доменное событие)
**Определение:** Факт, что произошло что-то важное в домене.

**Характеристики:**
- Immutable (неизменяемо)
- Имеет timestamp
- Публикуется Aggregate Root'ом
- Может слушаться другими контекстами

**Пример:**
```java
class OrderCreated extends DomainEvent {
    OrderId orderId;
    UserId userId;
    Money totalAmount;
    Instant createdAt;
}

// Aggregate Root публикует событие
class Order {
    static Order create(UserId userId, List<LineItem> items) {
        Order order = new Order(userId, items);
        order.publishEvent(new OrderCreated(
            order.id,
            userId,
            order.totalAmount
        ));
        return order;
    }
}

// Другой контекст слушает событие
class PaymentService implements DomainEventListener {
    void onOrderCreated(OrderCreated event) {
        // Инициировать платеж
        processPayment(event.orderId, event.totalAmount);
    }
}
```

---

### Factory (Фабрика)
**Определение:** Инкапсулирует сложную логику создания Aggregate'ов или Entity'й.

**Пример:**
```java
class OrderFactory {
    Order createFromShoppingCart(ShoppingCart cart, UserId userId) {
        List<LineItem> items = cart.getItems()
            .stream()
            .map(cartItem -> new LineItem(
                cartItem.getProductId(),
                cartItem.getQuantity(),
                cartItem.getPrice()
            ))
            .collect(toList());
        
        return new Order(userId, items);
    }
}
```

---

## 🏛️ Архитектурные слои

### Domain Layer (Доменный слой)
**Содержит:** Entity'ы, Value Object'ы, Aggregate Root'ы, Repository интерфейсы, Domain Service'ы, Domain Event'ы

**Характеристика:** НЕ зависит ни от чего (только от себя)

**Пример структуры:**
```
domain/
├── order/
│   ├── Order.java           (Aggregate Root)
│   ├── LineItem.java        (Entity)
│   ├── OrderRepository.java  (Interface)
│   ├── OrderCreated.java    (Domain Event)
│   └── OrderService.java    (Domain Service, если нужен)
├── payment/
│   ├── Payment.java
│   ├── PaymentRepository.java
│   └── PaymentProcessed.java
└── shared/
    ├── Money.java           (Shared Value Object)
    └── UserId.java          (Shared Value Object)
```

---

### Application Layer (Слой приложения)
**Содержит:** Use Case'ы, Application Service'ы, Command/Query DTO'ы

**Ответственность:** Оркестрация доменной логики

**Пример:**
```java
class CreateOrderApplicationService {
    OrderRepository orderRepository;
    ShoppingCartRepository cartRepository;
    
    CreateOrderResponse execute(CreateOrderCommand command) {
        ShoppingCart cart = cartRepository.findById(command.cartId);
        Order order = Order.createFromCart(cart, command.userId);
        orderRepository.save(order);
        return new CreateOrderResponse(order.getId());
    }
}
```

---

### Infrastructure Layer (Слой инфраструктуры)
**Содержит:** Реализации Repository'ев, HTTP клиенты, Message Queue адаптеры, конфигурация БД

**Ответственность:** Технические детали

---

### Presentation Layer (Слой представления)
**Содержит:** REST контроллеры, gRPC сервисы, Event listener'ы

**Ответственность:** Трансформация входящих запросов в Command'ы

---

## 🔌 Паттерны коммуникации

### Synchronous Communication (Синхронная коммуникация)
**Когда:** контекст A требует немедленный ответ от контекста B

```
ClientService → OrderService (REST API) → PaymentService (REST API)
```

**Минусы:** сильная связанность, если PaymentService недоступен, падает OrderService

---

### Asynchronous Communication (Асинхронная коммуникация)
**Когда:** контекст A публикует событие, контекст B слушает независимо

```
OrderService → EventBroker
                   ↓
            PaymentService (слушает)
            NotificationService (слушает)
            AnalyticsService (слушает)
```

**Плюсы:** слабая связанность, контексты могут развиваться независимо

---

### Anti-Corruption Layer (ACL)
**Определение:** Адаптер, который защищает твой контекст от деталей других контекстов.

**Пример:**
```java
// ✅ ACL в PaymentService для использования ExternalPaymentGateway
class PaymentGatewayAdapter {
    ExternalPaymentGateway externalGateway;
    
    PaymentResult processPayment(Money amount, PaymentMethod method) {
        // Переводим внешний API в наши объекты
        ExternalPaymentRequest extRequest = 
            new ExternalPaymentRequest(
                amount.toDecimal(),
                method.getCardNumber()
            );
        
        ExternalPaymentResponse extResponse = 
            externalGateway.charge(extRequest);
        
        // Переводим ответ в наши объекты
        return new PaymentResult(
            extResponse.isSuccess() ? 
                PaymentStatus.PAID : PaymentStatus.FAILED
        );
    }
}
```

---

## 📊 Архитектурные паттерны

### Monolith (Монолит)
**Структура:** Все контексты в одном приложении

```
app/
├── order/
├── payment/
├── delivery/
└── notification/
```

**Плюсы:** простота, один язык программирования
**Минусы:** при росте становится сложным масштабировать

---

### Microservices (Микросервисы)
**Структура:** Каждый контекст = отдельное приложение

```
order-service/
payment-service/
delivery-service/
notification-service/
```

**Плюсы:** независимое развитие, масштабирование
**Минусы:** сложность интеграции, операционные издержки

---

### Modular Monolith (Модульный монолит)
**Структура:** Монолит с четкими границами между модулями (как микросервисы, но в одном приложении)

```
app/
├── order-module/ (отдельный пакет)
├── payment-module/ (отдельный пакет)
└── shared-kernel/
```

**Плюсы:** четкая структура, готово для миграции на микросервисы
**Минусы:** все еще в одном приложении

---

## 📝 Резюме

| Термин | Это что? | Пример |
|--------|----------|--------|
| **Bounded Context** | Граница с единым языком и моделью | OrderManagement, PaymentProcessing |
| **Entity** | Объект с ID, может меняться | Order, User |
| **Value Object** | Объект без ID, не меняется | Money, Address |
| **Aggregate Root** | Главная Entity в группе | Order (управляет LineItem'ами) |
| **Repository** | Интерфейс для сохранения Aggregate'ов | OrderRepository |
| **Domain Service** | Логика без конкретной Entity | PaymentProcessor |
| **Domain Event** | Факт, что произошло | OrderCreated |
| **Factory** | Логика создания сложных объектов | OrderFactory |

---

**Версия:** 1.0
**Автор:** DDD Reference Guide
