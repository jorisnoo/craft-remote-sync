# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Run tests
test:
    vendor/bin/pest

# Run tests with coverage
test-coverage:
    vendor/bin/pest --coverage

# Run all checks
check: test

# Run the checks GitHub runs, with the installed dependencies
verify:
    composer validate --strict
    composer check-platform-reqs
    composer audit
    REMOTE_SYNC_TEST_MYSQL=1 composer test
