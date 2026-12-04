@mod @mod_facetoface @mod_facetoface_commerce
Feature: A place in a face-to-face activity can be bought, choosing the session
  In order to sell places in any session of an activity
  As a learner
  I need to choose a session and pay for a place in it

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
      | activity         | facetoface |
      | course           | C1         |
      | idnumber         | f2f1       |
      | name             | Seminar 1  |
      | display          | 1          |
      | ecommerceenabled | 1          |
    And the following "mod_facetoface > sessions" exist:
      | facetoface | timestart                         | timefinish                        |
      | Seminar 1  | ##first day of next month 10:00## | ##first day of next month 11:00## |
      | Seminar 1  | ##first day of next month 14:00## | ##first day of next month 15:00## |
    And the following "local_commerce > products" exist:
      | name      |
      | A product |
    And the following "local_commerce > benefits" exist:
      | product   | pluginname     | instance  | instancetype |
      | A product | mod_facetoface | Seminar 1 | activity     |
    And the following "local_commerce > prices" exist:
      | product   |
      | A product |

  Scenario: An enrolled learner buys a place in the session they sign up for
    Given I am on the "f2f1" "facetoface activity" page logged in as "student1"
    When I click on "Sign-up" "link" in the "2:00 PM - 3:00 PM" "table_row"
    And I press "Sign-up and pay"
    Then I should see "Your purchase of A product has been successful."
    And I should see "Booked" in the "2:00 PM - 3:00 PM" "table_row"
    And I should not see "Booked" in the "10:00 AM - 11:00 AM" "table_row"

  Scenario: An enrolled learner chooses a session in the product catalogue
    Given I log in as "student1"
    And I visit "/local/commerce/browseproducts.php"
    And I should see "Course 1, Seminar 1"
    When I click on "Checkout" "button"
    Then I should see "Your purchase of A product has been successful."
    And I should see "Booked" in the "10:00 AM - 11:00 AM" "table_row"
