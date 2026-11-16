# Архитектурные паттерны и примеры

Примеры различных архитектурных подходов, которые скилл может предложить в зависимости от требований.

---

## 1️⃣ Простой монолит (Monolith)

**Когда использовать:**
- Стартап, < 10 разработчиков
- Требования еще не четкие (сразу не все известно)
- Размер системы небольшой
- Одна команда разработки

**Структура:**

```
ecommerce-app/
├── src/
│   ├── order/
│   │   ├── domain/
│   │   │   ├── Order.java
│   │   │   ├── LineItem.java
│   │   │   └── OrderRepository.java
│   │   ├── application/
│   │   │   └── CreateOrderService.java
│   │   ├── infrastructure/
│   │   │   ├── OrderRepositorySQL.java
│   │   │   └── OrderController.java
│   │   └── Order.feature (тесты)
│   │
│   ├── payment/
│   │   ├── domain/...
│   │   ├── application/...
│   │   └── infrastructure/...
│   │
│   ├── delivery/
│   │   ├── domain/...
│   │   └── ...
│   │
│   └── shared/
│       ├── Money.java
│       ├── UserId.java
│       └── DomainEvent.java
│
├── resources/
│   └── db/
│       ├── migration_001_orders.sql
│       ├── migration_002_payments.sql
│       └── migration_003_deliveries.sql
│
└── pom.xml
```

**БД:**
```sql
-- Одна база данных, несколько таблиц с префиксами
CREATE TABLE order_orders (...);
CREATE TABLE order_line_items (...);
CREATE TABLE payment_payments (...);
CREATE TABLE delivery_shipments (...);
```

**Коммуникация между контекстами:**
```java
// Синхронные вызовы через Java интерфейсы
class CreateOrderService {
    OrderRepository orderRepository;
    PaymentService paymentService;  // ← Вызов другого контекста
    
    void execute(CreateOrderCommand cmd) {
        Order order = new Order(cmd.userId, cmd.items);
        orderRepository.save(order);
        
        // Синхронно обрабатываем платеж
        paymentService.charge(order.id, order.totalAmount);
    }
}
```

**Плюсы:**
- ✅ Простота развертывания
- ✅ Полная синхронизация данных
- ✅ Легко общаться между контекстами
- ✅ Проще отладка

**Минусы:**
- ❌ По мере роста становится сложным
- ❌ Сложнее масштабировать (весь монолит как одно целое)
- ❌ Риск, что изменение в одном контексте сломает другой

---

## 2️⃣ Модульный монолит (Modular Monolith)

**Когда использовать:**
- Система растет, контексты становятся независимыми
- Несколько команд, но еще в одном приложении
- Готовимся к миграции на микросервисы
- Нужна четкая структура кода

**Структура:**

```
ecommerce-monolith/
├── modules/
│   ├── order-module/         ← Отдельный модуль
│   │   ├── src/
│   │   │   ├── domain/...
│   │   │   ├── application/...
│   │   │   └── infrastructure/...
│   │   ├── resources/
│   │   │   └── db/migration_*.sql
│   │   ├── pom.xml           ← Свой pom.xml
│   │   └── README.md
│   │
│   ├── payment-module/       ← Отдельный модуль
│   │   ├── src/...
│   │   ├── pom.xml
│   │   └── README.md
│   │
│   ├── delivery-module/
│   │   ├── src/...
│   │   └── pom.xml
│   │
│   └── shared-kernel/        ← Общий код
│       ├── src/
│       │   ├── Money.java
│       │   ├── UserId.java
│       │   └── DomainEvent.java
│       └── pom.xml
│
├── api-gateway/              ← REST API слой
│   ├── src/
│   │   ├── OrderController.java
│   │   ├── PaymentController.java
│   │   └── ErrorHandler.java
│   └── pom.xml
│
└── pom.xml (parent)
```

**БД:**
```sql
-- Одна база, но несколько схем (одна на модуль)
CREATE SCHEMA order_management;
CREATE SCHEMA payment_processing;
CREATE SCHEMA delivery_coordination;

CREATE TABLE order_management.orders (...);
CREATE TABLE payment_processing.payments (...);
```

**Коммуникация между модулями:**

```java
// Вариант 1: Синхронные вызовы через Event Bus (внутри приложения)
class CreateOrderService {
    EventBus eventBus;  // ← Внутренний Event Bus
    
    void execute(CreateOrderCommand cmd) {
        Order order = new Order(cmd.userId, cmd.items);
        orderRepository.save(order);
        
        // Публикуем событие для других модулей
        eventBus.publish(new OrderCreated(order.id, order.totalAmount));
    }
}

// Другой модуль слушает событие
@EventListener
class PaymentModuleOrderListener {
    void onOrderCreated(OrderCreated event) {
        paymentService.charge(event.orderId, event.totalAmount);
    }
}
```

**Плюсы:**
- ✅ Четкие границы между модулями
- ✅ Каждый модуль может развиваться независимо
- ✅ Легко мигрировать модуль на микросервис позже
- ✅ Все еще просто развертывается (один .jar файл)
- ✅ Полная синхронизация данных

**Минусы:**
- ❌ Все еще в одном процессе (падение одного модуля = падение всего)
- ❌ Сложнее масштабировать отдельные модули
- ❌ Требует строгой дисциплины в отношении границ

---

## 3️⃣ Микросервисная архитектура (Microservices)

**Когда использовать:**
- Несколько независимых команд
- Контексты масштабируются независимо
- Требуется высокая надежность
- Система большая и сложная

**Структура:**

```
ecommerce-platform/
├── order-service/          ← Микросервис 1
│   ├── src/
│   │   ├── domain/...
│   │   ├── application/...
│   │   └── infrastructure/...
│   ├── pom.xml
│   ├── Dockerfile
│   └── README.md
│
├── payment-service/        ← Микросервис 2
│   ├── src/...
│   ├── pom.xml
│   ├── Dockerfile
│   └── README.md
│
├── delivery-service/
│   ├── src/...
│   ├── pom.xml
│   └── Dockerfile
│
├── notification-service/
│   ├── src/...
│   └── ...
│
├── api-gateway/            ← API Gateway (entry point)
│   ├── src/...
│   └── Dockerfile
│
├── docker-compose.yml
└── kubernetes/             ← K8s configuration
    ├── order-service.yaml
    ├── payment-service.yaml
    └── ...
```

**БД (Каждый сервис своя БД):**
```sql
-- Order Service
CREATE DATABASE order_service;
CREATE TABLE order_service.orders (...);

-- Payment Service
CREATE DATABASE payment_service;
CREATE TABLE payment_service.payments (...);

-- Delivery Service
CREATE DATABASE delivery_service;
CREATE TABLE delivery_service.shipments (...);
```

**Коммуникация между сервисами:**

```
Вариант 1: REST API (Синхронная)
┌─────────────────────────────────────────────┐
│ OrderService (REST endpoint)                │
│  POST /api/v1/orders                        │
└─────────────────────────────────────────────┘
           ↓ HTTP POST
┌─────────────────────────────────────────────┐
│ PaymentService (REST endpoint)              │
│  POST /api/v1/payments                      │
└─────────────────────────────────────────────┘

Вариант 2: Message Queue (Асинхронная) ← РЕКОМЕНДУЕТСЯ
┌──────────────────────────────────────────────┐
│ OrderService                                 │
│  Publish: order.created                      │
└────────────────────┬─────────────────────────┘
                     ↓
         ┌───────────────────────┐
         │   RabbitMQ / Kafka    │ ← Event Broker
         │   (Message Queue)     │
         └───────────────────────┘
         ↓             ↓          ↓
    ┌──────┐     ┌──────────┐  ┌────────────┐
    │Payment│    │ Delivery │  │Notification│
    │Service│    │ Service  │  │ Service    │
    └──────┘     └──────────┘  └────────────┘
```

**Пример асинхронной коммуникации:**

```java
// Order Service публикует событие
class CreateOrderService {
    MessageBroker messageBroker;
    
    void execute(CreateOrderCommand cmd) {
        Order order = new Order(cmd.userId, cmd.items);
        orderRepository.save(order);
        
        // Публикуем событие в очередь
        messageBroker.publish("order.created", 
            new OrderCreatedEvent(order.id, order.totalAmount));
    }
}

// Payment Service слушает событие (независимо)
@MessageListener("order.created")
class PaymentServiceOrderListener {
    void onOrderCreated(OrderCreatedEvent event) {
        paymentService.charge(event.orderId, event.totalAmount);
    }
}

// Notification Service слушает то же событие
@MessageListener("order.created")
class NotificationServiceOrderListener {
    void onOrderCreated(OrderCreatedEvent event) {
        emailService.sendNotification(event.orderId);
    }
}
```

**Плюсы:**
- ✅ Полная независимость контекстов
- ✅ Масштабируется горизонтально (add more instances)
- ✅ Разные команды могут работать на разных языках
- ✅ Падение одного сервиса не сломает другие (если правильно спроектировано)
- ✅ Асинхронная коммуникация позволяет не ждать ответов

**Минусы:**
- ❌ Сложность операционного управления
- ❌ Сложность отладки (логи раскиданы по сервисам)
- ❌ Data consistency вызовы (CAP теорема)
- ❌ Усложненная коммуникация между сервисами
- ❌ Требует Message Broker (RabbitMQ, Kafka, etc)

---

## 4️⃣ Гибридная архитектура (Hybrid)

**Когда использовать:**
- Часть системы простая и не меняется часто (монолит)
- Часть системы сложная и требует независимого развития (микросервисы)

**Структура:**

```
ecommerce-hybrid/
├── monolith-app/                    ← Монолит (простые контексты)
│   ├── src/
│   │   ├── user-profile/            (User, Profile)
│   │   ├── catalog/                 (Products, Categories)
│   │   ├── review/                  (Reviews, Ratings)
│   │   └── shared/
│   ├── pom.xml
│   └── Dockerfile
│
├── order-service/                   ← Микросервис (сложный контекст)
│   ├── src/...
│   └── Dockerfile
│
├── payment-service/                 ← Микросервис (сложный контекст)
│   ├── src/...
│   └── Dockerfile
│
├── delivery-service/                ← Микросервис (сложный контекст)
│   ├── src/...
│   └── Dockerfile
│
├── api-gateway/
│   ├── src/...
│   └── Dockerfile
│
└── docker-compose.yml
```

**Распределение контекстов:**

```
Монолит (один процесс):
- UserProfile (стабильный, не растет)
- ProductCatalog (стабильный, не растет)
- Review (медленно растет)

Микросервисы (отдельные процессы):
- OrderManagement (быстро растет, сложная логика)
- PaymentProcessing (критичный, требует масштабирования)
- DeliveryCoordination (требует независимого развития)
```

**Коммуникация:**

```
┌─────────────────────────────────────┐
│ Monolith                            │
│ ├── User Service                    │
│ ├── Catalog Service                 │
│ └── Review Service                  │
└────────┬────────────────────────────┘
         │ REST API / Event Bus
         ↓
┌────────────────────────┐
│ Order Service          │
└────────┬───────────────┘
         │ REST / Events
         ↓
┌────────────────────────┐
│ Payment Service        │
└────────┬───────────────┘
         │ REST / Events
         ↓
┌────────────────────────┐
│ Delivery Service       │
└────────────────────────┘
```

**Плюсы:**
- ✅ Баланс сложности и масштабируемости
- ✅ Стабильные контексты остаются в монолите (просто)
- ✅ Растущие контексты как микросервисы (гибко)
- ✅ Постепенная миграция из монолита в микросервисы

**Минусы:**
- ❌ Требует хорошего понимания, какие контексты в монолит, какие в сервисы
- ❌ Усложненная коммуникация между монолитом и сервисами

---

## 📊 Сравнительная таблица

| Критерий | Монолит | Модульный монолит | Микросервисы | Гибрид |
|----------|---------|-------------------|--------------|--------|
| **Сложность** | 🟢 Низкая | 🟡 Средняя | 🔴 Высокая | 🟡 Средняя |
| **Масштабируемость** | 🔴 Сложно | 🟡 Средне | 🟢 Просто | 🟡 Средне |
| **Скорость разработки** | 🟢 Быстро | 🟡 Средне | 🔴 Медленно | 🟡 Средне |
| **Операционная сложность** | 🟢 Просто | 🟡 Средне | 🔴 Сложно | 🟡 Средне |
| **Кол-во команд** | < 5 | 5-15 | 15+ | 5-15 |
| **Размер системы** | Маленькая | Средняя | Большая | Средняя-Большая |
| **Independent deployment** | ❌ Нет | ⚠️ Сложно | ✅ Да | ⚠️ Частично |

---

## 🎯 Рекомендации по выбору

### Выбери **Монолит**, если:
- Стартап (< 10 разработчиков)
- Требования не четкие и часто меняются
- Система небольшая
- Нужна скорость выхода на рынок (MVP)

### Выбери **Модульный монолит**, если:
- Система растет (10-30 разработчиков)
- Контексты становятся независимыми
- Нужна четкая структура кода
- Готовишься к масштабированию

### Выбери **Микросервисы**, если:
- Много независимых команд (30+ разработчиков)
- Контексты требуют разного масштабирования
- Требуется высокая надежность
- Система уже большая и сложная

### Выбери **Гибридный подход**, если:
- Часть контекстов стабильна (монолит)
- Часть контекстов растет быстро (микросервисы)
- Постепенное масштабирование

---

**Версия:** 1.0
**Автор:** Architecture Patterns Guide
