@mod @mod_facetoface @mod_facetoface_commerce
Feature: Places in a face-to-face session can be bought through local_commerce
  In order to sell places in a session
  As a learner
  I need to pay for a place when I sign up

  # Skipped unless the optional local_commerce plugin is installed.
  Background:
    Given the local_commerce plugin is installed
    And the local_vouchers plugin is installed
    And the following config values are set as admin:
      | config                 | value        | plugin         |
      | defaultpaymentprovider | nullprovider | local_commerce |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Student   | 1        | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activity" exists:
      | activity | facetoface |
      | course   | C1         |
      | idnumber | f2f1       |
      | name     | Seminar 1  |
      | display  | 1          |
    And the following "mod_facetoface > sessions" exist:
      | facetoface | timestart                         | timefinish                        | ecommerceenabled |
      | Seminar 1  | ##first day of next month 10:00## | ##first day of next month 11:00## | 1                |
    And the following "local_commerce > products" exist:
      | name      |
      | A product |
    And the following "local_commerce > benefits" exist:
      | product   | pluginname     | instance                          | instancetype |
      | A product | mod_facetoface | ##first day of next month 10:00## | session      |
    And the following "local_commerce > prices" exist:
      | product   |
      | A product |

  Scenario: An enrolled learner buys a place when signing up from within the activity
    Given I am on the "f2f1" "facetoface activity" page logged in as "student1"
    When I follow "Sign-up"
    And I press "Sign-up and pay"
    Then I should see "Your purchase of A product has been successful."
    And I should see "Booked"

  Scenario: An enrolled learner buys a place from the product catalogue
    Given I log in as "student1"
    And I visit "/local/commerce/browseproducts.php"
    When I click on "Checkout" "button"
    Then I should see "Your purchase of A product has been successful."
    And I should see "Booked"

  Scenario: Someone who may ignore e-commerce signs up without paying
    Given I am on the "f2f1" "facetoface activity" page logged in as "admin"
    When I follow "Sign-up"
    Then I should not see "Sign-up and pay"
    And I press "Sign-up"
    And I should see "Your booking has been completed."
