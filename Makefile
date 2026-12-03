.PHONY: up down test lint

up:
	docker compose up -d --build

down:
	docker compose down

lint:
	find . -name "*.php" -not -path "./vendor/*" -exec php -l {} +

test:
	phpunit tests/LeaveCalculatorTest.php
