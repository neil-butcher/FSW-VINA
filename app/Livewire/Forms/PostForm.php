<?php

namespace App\Livewire\Forms;

use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyStudent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportValidation\HandlesValidation;
use Livewire\Form;

class PostForm extends Form
{
    use HandlesValidation;

    public ?SurveyAnswer $answers;

    #[Computed(persist: true)]
    public function getStudent(): SurveyStudent
    {
        return SurveyStudent::find(session::get('student-id'));
    }

    #[Computed(persist: true)]
    public function getSurvey(): Survey
    {
        return Survey::find(session::get('survey-id'));
    }

    #[Computed(persist: true)]
    public function getStudentsWithoutActiveStudent(): array
    {
        return SurveyStudent::where('survey_id', $this->getSurvey()->id)
            ->whereNot('id', $this->getStudent()->id)
            ->orderBy('name')
            ->get()
            ->toArray();
    }

    /**
     * Students the active student selected in an earlier select_students question.
     * Used to narrow the options of a later select_students question
     * (e.g. "Who are your friends?" -> "Of those, who do you see online?").
     */
    public function getStudentsSelectedInQuestion(int $questionId): array
    {
        $answer = SurveyAnswer::where('student_id', $this->getStudent()->id)
            ->where('question_id', $questionId)
            ->first();

        $selectedIds = $answer?->student_answer;
        if (! is_array($selectedIds) || empty($selectedIds)) {
            return [];
        }

        return SurveyStudent::where('survey_id', $this->getSurvey()->id)
            ->whereNot('id', $this->getStudent()->id)
            ->whereIn('id', $selectedIds)
            ->orderBy('name')
            ->get()
            ->toArray();
    }

    /**
     * The question id set in question_options.filter_by_question, or null when not filtered.
     */
    public static function getFilterQuestionId(SurveyQuestion $question): ?int
    {
        $filterQuestionId = $question->question_options['filter_by_question'] ?? null;

        return empty($filterQuestionId) ? null : (int) $filterQuestionId;
    }

    /**
     * question_options.only_show_if = {"question": <question_id>, "option": <option id or list of ids>}:
     * the question is only shown when the participant picked one of these options in that earlier question,
     * for any student (per-student answers) or in the answer itself. Without the setting it is always shown.
     */
    public function isShownByAnswer(SurveyQuestion $question): bool
    {
        $condition = $question->question_options['only_show_if'] ?? null;
        if (empty($condition['question']) || ! isset($condition['option'])) {
            return true;
        }
        $options = (array) $condition['option'];

        $answers = SurveyAnswer::where('student_id', $this->getStudent()->id)
            ->where('question_id', (int) $condition['question'])
            ->get();

        foreach ($answers as $answer) {
            $studentAnswer = $answer->student_answer;
            $picked = is_array($studentAnswer) && array_key_exists('value', $studentAnswer)
                ? (array) $studentAnswer['value']   // per-student answer: {"student_id": .., "value": ..}
                : (array) $studentAnswer;
            if (array_intersect($picked, $options)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Students for a select_students / select_for_subject / select_multiple question:
     * everyone in the class, or only those selected in the question referenced by
     * question_options.filter_by_question.
     */
    public function getStudentsForQuestion(SurveyQuestion $question): array
    {
        return $this->filterStudentsForQuestion($this->getStudentsWithoutActiveStudent(), $question);
    }

    /**
     * Narrow an already built list of students to those selected in the question referenced by
     * question_options.filter_by_question. Returns the list unchanged when no filter is set.
     */
    public function filterStudentsForQuestion(array $students, SurveyQuestion $question): array
    {
        $filterQuestionId = self::getFilterQuestionId($question);
        if ($filterQuestionId === null) {
            return $students;
        }

        $allowedIds = array_column($this->getStudentsSelectedInQuestion($filterQuestionId), 'id');

        return array_values(array_filter(
            $students,
            fn ($student) => in_array($student['id'], $allowedIds)
        ));
    }

    /**
     * For per-subject (json) answers of a filtered question: remove answers about students that
     * are no longer in the filtered list, and remove those students from multi-select answer values.
     * This keeps answers consistent when the participant goes back and changes the earlier question.
     */
    public function pruneSubjectAnswersToStudents(SurveyQuestion $question, array $students): void
    {
        $allowedIds = array_column($students, 'id');

        $answers = SurveyAnswer::where('student_id', $this->getStudent()->id)
            ->where('question_id', $question->id)
            ->get();

        foreach ($answers as $answer) {
            $studentAnswer = $answer->student_answer;
            if (! isset($studentAnswer['student_id'])) {
                continue;
            }
            if (! in_array($studentAnswer['student_id'], $allowedIds)) {
                $answer->delete();

                continue;
            }
            if (isset($studentAnswer['value']) && is_array($studentAnswer['value'])) {
                $value = array_values(array_filter(
                    $studentAnswer['value'],
                    fn ($id) => in_array($id, $allowedIds)
                ));
                if ($value !== $studentAnswer['value']) {
                    $studentAnswer['value'] = $value;
                    $answer->student_answer = $studentAnswer;
                    $answer->save();
                }
            }
        }
    }

    #[Computed(persist: true)]
    public function getStudentsOtherEthnicityWithResponse($questionId): array
    {
        return SurveyStudent::where('survey_id', $this->getSurvey()->id)
            ->where('survey_students.id', '!=', $this->getStudent()->id)
            ->where('survey_answers.student_answer->country_id', '!=', 1)
            ->where('survey_answers.student_answer->country_id', '!=', 7)
            ->where('survey_answers.student_answer->country_id', '!=', null)
            ->where('question_id', $questionId)
            ->join('survey_answers', 'survey_answers.student_id', '=', 'survey_students.id')
            ->select('survey_students.*')
            ->get()
            ->toArray();
    }

    public function getStudentsFotQuestion49($questionId): array
    {
        $selected = SurveyAnswer::where('student_id', $this->getStudent()->id)
            ->where('question_id', '=', 48);
        if (! $selected->exists()) {
            return [];
        }
        $selectedStudents = $selected->get('student_answer')->first()->student_answer;

        $students = SurveyStudent::where('survey_id', $this->getSurvey()->id)
            ->select('survey_students.*')
            ->where('survey_students.id', '!=', $this->getStudent()->id)
            ->whereIn('survey_students.id', $selectedStudents)
            ->where(function ($query) {
                $query->where('survey_answers.student_answer->country_id', '=', 1)
                    ->orWhere('survey_answers.student_answer->country_id', '=', 7)
                    ->orWhere('survey_answers.student_answer->country_id', '=', null);
            })
            ->where('question_id', $questionId)
            ->join('survey_answers', 'survey_students.id', '=', 'survey_answers.student_id')
            ->get()
            ->toArray();

        // These students did not awnser the dependent question. So they are included.
        $studentsLate = SurveyStudent::where('survey_id', $this->getSurvey()->id)
            ->select('survey_students.*')
            ->where('survey_students.id', '!=', $this->getStudent()->id)
            ->whereIn('survey_students.id', $selectedStudents)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('survey_answers')
                    ->whereRaw('survey_students.id = survey_answers.student_id');
            })
            ->get()
            ->toArray();

        return array_merge($students, $studentsLate);
    }

    //    public function getStudentsNotInFriendsSelected(): array
    //    {
    //        $answers = SurveyAnswer::where('student_id', $this->getStudent()->id)
    //            ->where('question_id', '=', 10)
    //            ->get('student_answer')->first()->student_answer;
    //
    //        return $this->getStudent()
    //            ->whereNot('id', $this->getStudent()->id)
    //            ->whereNotIn('id', $answers)
    //            ->where('survey_id', '=', $this->getSurvey()->id)
    //            ->get()
    //            ->toArray();
    //    }
    //
    //    public function getStudentsFriendsRelationsSelected(): array
    //    {
    //        $answers = SurveyAnswer::where('survey_answers.student_id', $this->getStudent()->id)
    //            ->where('survey_answers.question_id', 12) // friends of friends
    //            ->join('survey_students', 'survey_answers.student_id', '=', 'survey_students.id')
    //            ->where('survey_students.survey_id', '=', $this->getSurvey()->id)
    //            ->get(['survey_answers.student_answer'])
    //            ->toArray();
    //
    //        $allFriends = [];
    //        // flat student array for import
    //        foreach ($answers as $answer) {
    //            if (isset($answer['student_answer']['value'])) {
    //                foreach ($answer['student_answer']['value'] as $selectedFriend) {
    //                    $allFriends[] = ['id' => $answer['student_answer']['student_id'], 'relation_id' => $selectedFriend];
    //                }
    //            }
    //        }
    //
    //        $uniqueStudents = [];
    //
    //        try {
    //            $uniqueStudents = array_unique(
    //                array_merge(array_column($allFriends, 'id'), array_column($allFriends, 'relation_id'))
    //            );
    //        } catch (\Exception $e) {
    //            dd($e->getMessage(), $allFriends);
    //        }
    //
    //        $students = $this->getStudent()
    //            ->whereIn('id', $uniqueStudents)
    //            ->where('survey_id', $this->getSurvey()->id)
    //            ->get()
    //            ->toArray();
    //
    //        return ['students' => $students, 'relations' => $allFriends];
    //    }

    public function createAnswer($answer, SurveyQuestion $jsonQuestions, int $stepId): void
    {
        SurveyAnswer::updateOrCreate(
            [
                'student_id' => $this->getStudent()->id,
                'question_id' => $jsonQuestions->id,
                'question_title' => $jsonQuestions->question_title,
            ],
            [
                'student_answer' => $answer,
                'question_type' => $jsonQuestions->question_type,
            ]
        );

        session::put([
            "step$stepId" => true,
        ]);
    }

    public function createJsonAnswer($answer, SurveyQuestion $jsonQuestions, int $stepId): void
    {
        SurveyAnswer::updateOrCreate(
            [
                'student_id' => $this->getStudent()->id,
                'question_id' => $jsonQuestions->id,
                'question_title' => $jsonQuestions->question_title,
            ],
            [
                'student_answer' => $answer,
                'question_type' => $jsonQuestions->question_type,
            ]
        );

        session::put([
            "step$stepId" => true,
        ]);
    }

    public function createStudent(string $name, string $surveyId, bool $setSession = true): void
    {
        $student = SurveyStudent::firstOrCreate([
            'name' => strip_tags($name),
            'survey_id' => strip_tags($surveyId),
            'uuid' => \Illuminate\Support\Str::uuid(),
        ]);

        if ($setSession) {
            session::put([
                'student-name' => strip_tags($name),
                'student-id' => strip_tags($student->id),
                'survey-id' => strip_tags($surveyId),
            ]);
        }
    }

    public function update()
    {
        $this->answers->update(
            $this->all()
        );
    }
}
