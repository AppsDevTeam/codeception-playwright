COMPOSE = docker compose -f tests/docker-compose.yml

test:
	$(COMPOSE) up -d --build --wait server testapp
	$(COMPOSE) run --rm php sh -c '\
		composer install --no-progress -q \
		&& vendor/bin/codecept build -q \
		&& vendor/bin/codecept run Browser \
		&& vendor/bin/codecept run Server \
		&& TEST_SHARD=1 vendor/bin/codecept run Shard \
		&& tests/run-failing.sh'

down:
	$(COMPOSE) down -v --remove-orphans

.PHONY: test down
