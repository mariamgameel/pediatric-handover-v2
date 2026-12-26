<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Doctor;
use App\Models\Patient;
use App\Policies\PatientPolicy;
use Tests\TestCase;

class PatientPolicyTest extends TestCase
{
    protected PatientPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new PatientPolicy();
    }

    public function test_non_admin_doctor_can_view_and_create_but_not_update_or_delete_patients(): void
    {
        $doctor = new Doctor();
        $doctor->is_admin = false;
        $patient = new Patient();

        $this->assertTrue($this->policy->viewAny($doctor));
        $this->assertTrue($this->policy->view($doctor, $patient));
        $this->assertTrue($this->policy->create($doctor));
        $this->assertTrue($this->policy->updateClinicalProfile($doctor, $patient));
        $this->assertFalse($this->policy->update($doctor, $patient));
        $this->assertFalse($this->policy->delete($doctor, $patient));
    }

    public function test_admin_doctor_has_full_management_access_to_patients(): void
    {
        $admin = new Doctor();
        $admin->is_admin = true;
        $patient = new Patient();

        $this->assertTrue($this->policy->viewAny($admin));
        $this->assertTrue($this->policy->view($admin, $patient));
        $this->assertTrue($this->policy->create($admin));
        $this->assertTrue($this->policy->updateClinicalProfile($admin, $patient));
        $this->assertTrue($this->policy->update($admin, $patient));
        $this->assertTrue($this->policy->delete($admin, $patient));
    }
}
